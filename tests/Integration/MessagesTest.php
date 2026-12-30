<?php

use Carbon\Carbon;
use DirectoryTree\Imap\Enums\ImapIdentifier;
use DirectoryTree\ImapEngine\Connection\ImapQueryBuilder;
use DirectoryTree\ImapEngine\DraftMessage;
use DirectoryTree\ImapEngine\Folder;
use DirectoryTree\ImapEngine\Message;
use DirectoryTree\ImapEngine\MessageData;
use DirectoryTree\ImapEngine\MessageData\Body;
use DirectoryTree\ImapEngine\MessageInterface;
use DirectoryTree\ImapEngine\MessageQuery;
use Illuminate\Support\ItemNotFoundException;

function folder(): Folder
{
    static $folder;

    $folder ??= uniqid('Folder');

    return mailbox()
        ->folders()
        ->firstOrCreate($folder);
}

beforeEach(function () {
    folder()->delete();
});

test('uid rejects command injection through the public query API', function (int|string|array $uid) {
    $folder = folder();
    $id = $folder->messages()->append(new DraftMessage(from: 'foo@example.com', text: 'Original message'))->uid();

    expect(fn () => $folder->messages()->uid($uid)->with(MessageData::headers(), MessageData::text())->get())
        ->toThrow(InvalidArgumentException::class);

    expect($folder->messages()->uid($id)->with(MessageData::headers(), MessageData::text())->firstOrFail()->text())->toBe('Original message');
    expect($folder->messages()->count())->toBe(1);
})->with([
    ["1\r\nX1 SELECT Secret\r\nX2 NOOP"],
    ["2\r\nX1 UID STORE 1:* +FLAGS.SILENT (\\Deleted)\r\nX2 EXPUNGE\r\nX3 NOOP"],
    [["1\r\nX1 NOOP"]],
]);

test('flag rejects command injection through the public message APIs', function (bool $query) {
    $folder = folder();
    $id = $folder->messages()->append(new DraftMessage(from: 'foo@example.com', text: 'Original message'))->uid();
    $target = $query ? $folder->messages()->uid($id) : $folder->messages()->findOrFail($id);

    expect(fn () => $target->flag("Seen2)\r\nX1 UID STORE 1:* +FLAGS.SILENT (\\Deleted)\r\nX2 EXPUNGE\r\nX3 NOOP (", '+'))
        ->toThrow(InvalidArgumentException::class);

    expect($folder->messages()->count())->toBe(1);
    expect($folder->messages()->with(MessageData::flags())->findOrFail($id)->flags())->not->toContain('\\Deleted');
})->with([false, true]);

test('it stores, searches and fetches a keyword containing a closing brace', function (): void {
    $folder = folder();
    $uid = $folder->messages()->append("Subject: Keyword\r\n\r\nBody")->uid();
    $folder->messages()->append("Subject: Unflagged\r\n\r\nBody");

    $folder->messages()->findOrFail($uid)->flag('project}alpha', '+');

    $message = $folder->messages()->keyword('project}alpha')->with(MessageData::flags())->sole();

    expect($message->uid())->toBe($uid);
    expect($message->flags())->toContain('project}alpha');
});

test('append rejects injected flags through the public query API', function () {
    $folder = folder();

    expect(fn () => $folder->messages()->append(
        new DraftMessage(from: 'foo@example.com', text: 'Original message'),
        ["Seen)\r\nX1 NOOP ("],
    ))->toThrow(InvalidArgumentException::class);

    expect($folder->messages()->count())->toBe(0);
});

test('it reads nested message parts without downloading the entire body', function (): void {
    $folder = folder();
    $uid = $folder->messages()->append(new DraftMessage(
        from: 'foo@example.com',
        to: 'bar@example.com',
        text: 'Hello',
        html: '<b>Hello</b>',
        attachments: [stub('attachment.txt')],
    ))->uid();

    $message = $folder->messages()->only(MessageData::bodyStructure())->findOrFail($uid);
    $structure = $message->bodyStructure();

    expect($structure->contentType())->toBe('multipart/mixed');
    expect($structure->find('1')->contentType())->toBe('multipart/alternative');
    expect($structure->text()->partNumber())->toBe('1.1');
    expect($structure->html()->partNumber())->toBe('1.2');
    expect($structure->find('2')->filename())->toBe('attachment.txt');
    expect($message->text(fetch: true))->toBe('Hello');
    expect($message->html(fetch: true))->toBe('<b>Hello</b>');
    expect($message->attachments(fetch: true)[0]->contents())->toBe(file_get_contents(stub('attachment.txt')));
    expect($message->hasBody())->toBeFalse();
});

test('it parses a message fetched with only the complete body section', function (): void {
    $folder = folder();
    $uid = $folder->messages()->append("Subject: Report\r\n\r\nMeeting at noon")->uid();
    $section = MessageData::section('');

    $message = $folder->messages()->only($section)->findOrFail($uid);

    expect($message->subject())->toBe('Report')
        ->and($message->text())->toStartWith('Meeting at noon')
        ->and((string) $message)->toBe($message->data()->get($section));
});

test('it fetches partial body sections and hydrates partial query data', function (): void {
    $folder = folder();
    $uid = $folder->messages()->append(
        "From: foo@example.com\r\nSubject: Partial body\r\nContent-Type: text/plain\r\n\r\nabcdefghij",
    )->uid();

    $preview = MessageData::text()->partial(2, 4);
    $message = $folder->messages()->with($preview)->findOrFail($uid);

    expect($message->data()->get($preview))->toBe('cdef')
        ->and($message->data()->get('BODY[TEXT]<2>'))->toBe('cdef')
        ->and($message->bodyPart('TEXT', offset: 7, length: 100))->toStartWith('hij')
        ->and($message->bodyPart('TEXT', offset: 100, length: 5))->toBe('');
});

test('reading part of a message without peeking updates its seen flag', function (): void {
    $folder = folder();
    $uid = $folder->messages()->append("Subject: Partial read\r\n\r\nabcdef")->uid();
    $message = $folder->messages()->with(MessageData::flags())->findOrFail($uid);

    expect($message->isSeen())->toBeFalse();
    expect($message->bodyPart('TEXT', peek: false, length: 3))->toBe('abc');

    expect($folder->messages()->with(MessageData::flags())->findOrFail($uid)->isSeen())->toBeTrue();
    expect($message->isSeen())->toBeTrue()
        ->and($message->hasBody())->toBeFalse();
});

test('building a query and appending leave the current folder selected until the first read', function () {
    $folder = folder();
    $mailbox = $folder->mailbox();
    $inbox = $mailbox->inbox();
    $inbox->select();

    $query = $folder->messages();
    expect($mailbox->selected($inbox))->toBeTrue();

    $uid = $query->append("Subject: Added\r\n\r\nBody")->uid();
    expect($mailbox->selected($inbox))->toBeTrue();

    expect($query->uids()->all())->toBe([$uid]);
    expect($mailbox->selected($folder))->toBeTrue();
});

test('the first search after another client appends a message includes its uid', function () {
    $folder = folder();
    $original = $folder->messages()->append("Subject: Original\r\n\r\nBody")->uid();
    $query = $folder->messages();

    expect($query->uids()->all())->toBe([$original]);

    $other = mailbox()->folders()->findOrFail($folder->path());
    $added = $other->messages()->append("Subject: Added\r\n\r\nBody")->uid();

    expect($query->uids()->all())->toBe([$added, $original]);
});

test('each continues after the next batch is expunged', function () {
    $folder = folder();
    $oldest = $folder->messages()->append("Subject: Oldest\r\n\r\nBody")->uid();
    $middle = $folder->messages()->append("Subject: Middle\r\n\r\nBody")->uid();
    $newest = $folder->messages()->append("Subject: Newest\r\n\r\nBody")->uid();
    $uids = [];

    $query = $folder->messages()->with(MessageData::flags());
    $query->each(function (MessageInterface $message) use ($folder, $newest, $middle, &$uids) {
        $uids[] = $message->uid();

        if ($message->uid() === $newest) {
            $folder->messages()->destroy($middle, expunge: true);
        }
    }, chunkSize: 1);

    expect($uids)->toBe([$newest, $oldest]);
});

test('count', function () {
    $folder = folder();

    $folder->messages()->append(
        new DraftMessage(
            from: 'foo@email.com',
            text: 'hello world',
        ),
    );

    expect($folder->messages()->count())->toBe(1);
});

test('first', function () {
    $folder = folder();

    expect($folder->messages()->first())->toBeNull();

    $uid = $folder->messages()->append(
        new DraftMessage(from: 'foo@example.com', text: 'hello world'),
    )->uid();

    expect($folder->messages()->first()->uid())->toBe($uid);
});

test('first or fail', function () {
    $folder = folder();

    $uid = $folder->messages()->append(
        new DraftMessage(from: 'foo@example.com', text: 'hello world'),
    )->uid();

    $message = $folder->messages()->firstOrFail();

    expect($message->uid())->toBe($uid);
});

test('first or fail throws exception', function () {
    $folder = folder();

    $folder->messages()->firstOrFail();
})->throws(ItemNotFoundException::class);

test('find', function () {
    $folder = folder();

    $uid = $folder->messages()->append(
        new DraftMessage(
            from: 'foo@email.com',
            text: 'hello world',
        ),
    )->uid();

    $message = $folder->messages()->find($uid);

    expect($message)->toBeInstanceOf(Message::class);
});

test('find returns null for a missing message sequence number', function (): void {
    expect(folder()->messages()->find(1, ImapIdentifier::SequenceNumber))->toBeNull();
});

test('find resolves the current sequence number after an expunge', function (): void {
    $query = folder()->messages();
    $first = $query->append(new DraftMessage(from: 'foo@example.com', text: 'First'))->uid();
    $second = $query->append(new DraftMessage(from: 'foo@example.com', text: 'Second'))->uid();

    $query->destroy($first, expunge: true);

    expect($query->findOrFail(1, ImapIdentifier::SequenceNumber)->uid())->toBe($second);
    expect($query->find(2, ImapIdentifier::SequenceNumber))->toBeNull();
});

test('find or fail', function () {
    $folder = folder();

    $uid = $folder->messages()->append(
        new DraftMessage(
            from: 'foo@email.com',
            text: 'hello world',
        ),
    )->uid();

    $message = $folder->messages()->findOrFail($uid);

    expect($message)->toBeInstanceOf(Message::class);
});

test('find or fail throws exception', function () {
    $folder = folder();

    $folder->messages()->findOrFail(999);
})->throws(ItemNotFoundException::class);

test('get without fetches', function () {
    $folder = folder();

    $uid = $folder->messages()->append(
        new DraftMessage(
            from: 'foo@email.com',
            text: 'hello world',
        ),
    )->uid();

    $messages = $folder->messages()->get();

    expect($messages->count())->toBe(1);
    expect($messages->first()->uid())->toBe($uid);
});

test('get with fetches', function (callable $callback) {
    $folder = folder();

    $uid = $folder->messages()->append(
        new DraftMessage(
            from: 'foo@email.com',
            text: 'hello world',
        ),
    )->uid();

    $messages = $callback($folder->messages())->get();

    expect($messages->count())->toBe(1);
    expect($messages->first()->uid())->toBe($uid);
})->with([
    fn (MessageQuery $query) => $query->with(MessageData::text()),
    fn (MessageQuery $query) => $query->with(MessageData::flags()),
    fn (MessageQuery $query) => $query->with(MessageData::headers()),
    fn (MessageQuery $query) => $query->with(MessageData::size()),
]);

test('fetching headers after reading the body restores the subject and decodes the text', function () {
    $folder = folder();
    $folder->messages()->append(
        "Subject: Weekly report\r\n".
        "Content-Type: text/plain; charset=UTF-8\r\n".
        "Content-Transfer-Encoding: base64\r\n\r\n".
        base64_encode('Meeting at noon')
    );

    $message = $folder->messages()->with(MessageData::text())->firstOrFail();

    $message->text();

    expect($message->subject(fetch: true))->toBe('Weekly report');
    expect($message->text())->toBe('Meeting at noon');
});

test('get with size', function () {
    $folder = folder();

    $uid = $folder->messages()->append(
        new DraftMessage(
            from: 'foo@email.com',
            to: 'bar@email.com',
            subject: 'Test Subject',
            text: 'hello world',
        ),
    )->uid();

    // Fetch without size - should be null
    $messagesWithoutSize = $folder->messages()->get();
    expect($messagesWithoutSize->first()->size())->toBeNull();

    // Fetch with size - should have a value
    $messagesWithSize = $folder->messages()->with(MessageData::size())->get();
    $message = $messagesWithSize->first();

    expect($message->size())->toBeInt();
    expect($message->size())->toBeGreaterThan(0);
    expect($message->uid())->toBe($uid);
});

test('size reflects actual message size', function () {
    $folder = folder();

    $shortMessage = new DraftMessage(
        from: 'foo@email.com',
        text: 'short',
    );

    $longMessage = new DraftMessage(
        from: 'foo@email.com',
        text: str_repeat('This is a longer message with more content. ', 100),
    );

    $uid1 = $folder->messages()->append($shortMessage)->uid();
    $uid2 = $folder->messages()->append($longMessage)->uid();

    $messages = $folder->messages()->with(MessageData::size())->get();

    $short = $messages->find($uid1);
    $long = $messages->find($uid2);

    expect($short->size())->toBeInt();
    expect($long->size())->toBeInt();
    expect($long->size())->toBeGreaterThan($short->size());
});

test('append', function () {
    $folder = folder();

    $messages = $folder->messages();

    $uid = $messages->append(
        new DraftMessage(
            from: 'foo@email.com',
            to: 'bar@email.com',
            cc: 'baz@email.com',
            text: 'hello world',
            html: '<p>hello world</p>',
            attachments: [
                stub('attachment.txt'),
            ],
            date: $datetime = Carbon::now()->subYear(),
        ),
        ['\\Seen'],
    )->uid();

    $message = $messages
        ->with(
            MessageData::headers(),
            MessageData::flags(),
            MessageData::text(),
        )
        ->find($uid);

    expect($message->from()->email())->toBe('foo@email.com');
    expect($message->to()[0]->email())->toBe('bar@email.com');
    expect($message->cc()[0]->email())->toBe('baz@email.com');
    expect($message->date()->is($datetime))->toBeTrue();
    expect($message->text())->toBe('hello world');
    expect($message->html())->toBe('<p>hello world</p>');
    expect($message->hasAttachments())->toBeTrue();
    expect($message->attachmentCount())->toBe(1);
    expect($message->attachments()[0]->filename())->toBe('attachment.txt');
    expect(array_values(array_diff($message->flags(), ['\\Recent'])))->toBe(['\\Seen']);
});

test('flag', function () {
    $folder = folder();

    $messages = $folder->messages();

    $uid = $messages->append(
        new DraftMessage(
            from: 'foo@email.com',
            text: 'flag test'
        )
    )->uid();

    // Initially, message should not be marked as seen.
    $message = $messages->with(MessageData::flags())->find($uid);
    expect($message->isSeen())->toBeFalse();

    // Mark message as seen.
    $message->markSeen();
    $message = $messages->with(MessageData::flags())->find($uid);
    expect($message->isSeen())->toBeTrue();

    // Unmark message as seen.
    $message->unmarkSeen();
    $message = $messages->with(MessageData::flags())->find($uid);
    expect($message->isSeen())->toBeFalse();
});

test('updating a message flag preserves changes made by another client', function (): void {
    $folder = folder();
    $uid = $folder->messages()->append("Subject: Flags\r\n\r\nBody")->uid();

    $message = $folder->messages()->with(MessageData::flags())->findOrFail($uid);
    $other = mailbox()->folders()->findOrFail($folder->path())->messages()->findOrFail($uid);

    $other->markFlagged();
    $message->markSeen();

    expect($message->isFlagged())->toBeTrue()
        ->and($message->isSeen())->toBeTrue();

    $other->unmarkFlagged();
    $message->unmarkSeen();

    expect($message->isFlagged())->toBeFalse()
        ->and($message->isSeen())->toBeFalse();
});

test('copy', function () {
    $folder = folder();

    $messages = $folder->messages();

    $uid = $messages->append(
        new DraftMessage(
            from: 'foo@email.com',
            text: 'copy test'
        )
    )->uid();

    $message = $messages->with(MessageData::headers(), MessageData::text())->find($uid);

    $targetFolder = $folder->mailbox()->folders()->firstOrCreate(
        $targetFolderName = uniqid()
    );

    $newUid = $message->copy($targetFolderName);

    expect($newUid)->toBeInt();
    expect($newUid)->toBeGreaterThan(0);

    $copiedMessage = $targetFolder->messages()
        ->with(MessageData::text(), MessageData::headers())
        ->findOrFail($newUid);

    expect($copiedMessage->from()->email())->toBe('foo@email.com');
    expect($copiedMessage->text())->toBe('copy test');
});

test('move', function () {
    $folder = folder();

    $messages = $folder->messages();

    $uid = $messages->append(
        new DraftMessage(
            from: 'foo@email.com',
            text: 'move test'
        )
    )->uid();

    $message = $messages->with(MessageData::headers(), MessageData::text())->find($uid);

    $targetFolder = $folder->mailbox()->folders()->firstOrCreate(
        $targetFolderName = uniqid()
    );

    $targetFolder->messages()->append("Subject: Already here\r\n\r\nExisting message");

    $newUid = $message->move($targetFolderName);

    expect($newUid)->toBeInt();
    expect($folder->messages()->count())->toBe(0);
    expect($targetFolder->messages()->count())->toBe(2);

    $movedMessage = $targetFolder->messages()
        ->with(MessageData::headers(), MessageData::text())
        ->findOrFail($newUid);

    expect($movedMessage->from()->email())->toBe('foo@email.com');
    expect($movedMessage->text())->toBe('move test');
});

test('delete', function () {
    $messages = folder()->messages();

    $uid = $messages->append(
        new DraftMessage(
            from: 'foo@email.com',
            text: 'delete test'
        )
    )->uid();

    $message = $messages->find($uid);

    $message->delete();

    expect($messages->with(MessageData::flags())->find($uid)->isDeleted())->toBeTrue();
});

test('retrieves messages using or statement', function () {
    $folder = folder();

    $firstUid = $folder->messages()->append(
        new DraftMessage(
            from: 'foo@email.com',
            text: $firstUuid = uniqid(),
        ),
    )->uid();

    $secondUid = $folder->messages()->append(
        new DraftMessage(
            from: 'foo@email.com',
            text: $secondUuid = uniqid(),
        ),
    )->uid();

    $results = $folder->messages()
        ->where(fn (ImapQueryBuilder $q) => $q->body($firstUuid))
        ->orWhere(fn (ImapQueryBuilder $q) => $q->body($secondUuid))
        ->get();

    expect($results->count())->toBe(2);
    expect($results->find($firstUid))->toBeInstanceOf(Message::class);
    expect($results->find($secondUid))->toBeInstanceOf(Message::class);
});

test('retrieves messages by flag', function (string $flag, string $criteria) {
    $folder = folder();

    $uid = $folder->messages()->append(
        new DraftMessage(
            from: 'foo@email.com',
            text: 'hello world',
        ),
        [$flag],
    )->uid();

    expect(
        $folder->messages()
            ->where($criteria)
            ->body('hello world')
            ->first()
            ->uid()
    )->toBe($uid);

    expect(
        $folder->messages()
            ->where($criteria)
            ->body('invalid')
            ->first()
    )->toBeNull();
})->with([
    ['\\Seen', 'SEEN'],
    ['\\Draft', 'DRAFT'],
    ['\\Deleted', 'DELETED'],
    ['\\Flagged', 'FLAGGED'],
    ['\\Answered', 'ANSWERED'],
]);

test('fetching headers can explicitly mark a message as read', function () {
    $folder = folder();

    $uid = $folder->messages()->append(
        new DraftMessage(
            from: 'foo@email.com',
            text: 'hello world',
        ),
    )->uid();

    $folder->messages()
        ->with(MessageData::headers()->markAsRead())
        ->get();

    $message = $folder->messages()->with(MessageData::flags())->find($uid);

    expect($message->isSeen())->toBeTrue();
});

test('fetching a body section leaves unread messages unread by default', function (Body $item) {
    $folder = folder();

    $uid = $folder->messages()->append(
        new DraftMessage(
            from: 'foo@email.com',
            text: 'hello world',
        ),
    )->uid();

    $message = $folder->messages()->with($item)->firstOrFail();

    expect($message->data()->has($item))->toBeTrue();

    expect($folder->messages()->with(MessageData::flags())->findOrFail($uid)->isSeen())->toBeFalse();
})->with([
    'headers' => [MessageData::headers()],
    'text' => [MessageData::text()],
    'preview' => [MessageData::text()->partial(0, 4)],
    'numbered section' => [MessageData::section('1')],
]);

test('an OR filter added after an unfiltered query only returns matching messages', function (bool $sorted) {
    $folder = folder();
    $seen = $folder->messages()->append("Subject: Read\r\n\r\nBody", ['\\Seen'])->uid();
    $unseen = $folder->messages()->append("Subject: Unread\r\n\r\nBody")->uid();

    $query = $sorted ? $folder->messages()->sortBy('subject') : $folder->messages();

    expect($query->uids()->all())->toEqualCanonicalizing([$seen, $unseen]);
    expect($query->orWhere('unseen')->uids()->all())->toBe([$unseen]);
})->with([
    'SEARCH' => [false],
    'SORT' => [true],
]);

test('querying for unseen messages', function () {
    $folder = folder();

    $uid = $folder->messages()->append(
        new DraftMessage(
            from: 'foo@email.com',
            text: 'hello world',
        ),
    )->uid();

    expect($folder->messages()->unseen()->count())->toBe(1);

    $folder->messages()->with(MessageData::flags())->find($uid)->markSeen();

    expect($folder->messages()->unseen()->count())->toBe(0);
});

test('sort by subject', function () {
    $folder = folder();

    $uid1 = $folder->messages()->append(
        new DraftMessage(
            from: 'foo@email.com',
            subject: 'AAA First alphabetically',
            text: 'hello world',
        ),
    )->uid();

    $uid2 = $folder->messages()->append(
        new DraftMessage(
            from: 'foo@email.com',
            subject: 'ZZZ Last alphabetically',
            text: 'hello world',
        ),
    )->uid();

    // Ascending order: AAA should come before ZZZ
    $messagesAsc = $folder->messages()->sortBy('subject', 'asc')->get();
    expect($messagesAsc->map(fn (Message $message) => $message->uid())->all())->toEqual([$uid1, $uid2]);

    // Descending order: ZZZ should come before AAA
    $messagesDesc = $folder->messages()->sortBy('subject', 'desc')->get();
    expect($messagesDesc->map(fn (Message $message) => $message->uid())->all())->toEqual([$uid2, $uid1]);
});
