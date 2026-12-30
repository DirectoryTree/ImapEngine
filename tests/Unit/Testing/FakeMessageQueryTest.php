<?php

use Carbon\Carbon;
use DirectoryTree\Imap\Enums\ImapIdentifier;
use DirectoryTree\Imap\Enums\ImapSortDirection;
use DirectoryTree\Imap\Enums\ImapSortKey;
use DirectoryTree\Imap\Exceptions\Exception;
use DirectoryTree\Imap\Exceptions\ImapCapabilityException;
use DirectoryTree\Imap\Selection\QuickResync;
use DirectoryTree\ImapEngine\Collections\MessageCollection;
use DirectoryTree\ImapEngine\Enums\ImapFlag;
use DirectoryTree\ImapEngine\MessageData;
use DirectoryTree\ImapEngine\Testing\FakeFolder;
use DirectoryTree\ImapEngine\Testing\FakeMailbox;
use DirectoryTree\ImapEngine\Testing\FakeMessage;
use DirectoryTree\ImapEngine\Testing\FakeMessageQuery;
use Illuminate\Support\ItemNotFoundException;

test('it can be created with basic properties', function () {
    $folder = new FakeFolder('INBOX', messages: new MessageCollection([
        new FakeMessage(1),
        new FakeMessage(2),
    ]));

    $query = new FakeMessageQuery($folder);

    expect($query)->toBeInstanceOf(FakeMessageQuery::class);
});

test('fake queries compile all messages by default and preserve subsequent filters', function () {
    $query = new FakeMessageQuery(new FakeFolder('INBOX'));

    expect($query->compile()->parts)->toBe(['ALL']);
    expect($query->isEmpty())->toBeTrue();
    expect($query->subject('café')->compile()->parts)->toBe([
        'SUBJECT ', ['{5}', 'café'],
    ]);
});

test('it returns message collection', function () {
    $folder = new FakeFolder('INBOX', messages: new MessageCollection([
        new FakeMessage(1),
        new FakeMessage(2),
    ]));

    $query = new FakeMessageQuery($folder);
    $collection = $query->get();

    expect($collection)->toBeInstanceOf(MessageCollection::class);
    expect($collection)->toHaveCount(2);
});

test('fake messages expose configured fetch items on queries and synchronization results', function () {
    $preview = MessageData::text()->partial(2, 4);
    $section = MessageData::section('1.2');

    $folder = new FakeFolder('INBOX', messages: new MessageCollection([
        FakeMessage::make(7)
            ->withModSequence(43)
            ->with($preview, 'cdef')
            ->withBodyPart('1.2', null),
    ]));
    FakeMailbox::make(folders: [$folder], capabilities: ['CONDSTORE']);

    $query = $folder->messages()->with($preview, $section, MessageData::bodyStructure());
    $message = $query->firstOrFail();
    $changes = collect($query->changesSince(42, 7)->messages())->sole();

    foreach ([$message->data(), $changes] as $data) {
        expect($data->get($preview))->toBe('cdef');
        expect($data->has($section))->toBeTrue();
        expect($data->get($section, 'missing'))->toBeNull();
        expect($data->has(MessageData::bodyStructure()))->toBeFalse();
    }
});

test('fake queries and synchronization read the same updated message contents', function (): void {
    $message = FakeMessage::make(7)
        ->withHeaders('Subject: Monday')
        ->withBody('Meeting at noon')
        ->withModSequence(42);

    $folder = new FakeFolder('INBOX', messages: new MessageCollection([$message]));
    FakeMailbox::make(folders: [$folder], capabilities: ['CONDSTORE']);

    $query = $folder->messages()->only(MessageData::headers(), MessageData::text());

    expect($query->firstOrFail()->subject())->toBe('Monday');

    $message->withHeaders('Subject: Tuesday')->withModSequence(43);

    $changed = collect($query->changesSince(42, 7)->messages())->sole();

    expect($query->firstOrFail()->subject())->toBe('Tuesday');
    expect($changed->head())->toBe('Subject: Tuesday');
    expect($changed->body())->toBe('Meeting at noon');
    expect($changed->modSequence())->toBe(43);
    expect($changed->has(MessageData::flags()))->toBeFalse();
});

test('it returns UIDs in the requested order and page', function () {
    $folder = new FakeFolder('INBOX', messages: new MessageCollection([
        new FakeMessage(2),
        new FakeMessage(10),
        new FakeMessage(1),
    ]));

    $query = $folder->messages()->orderByUid('desc')->limit(2, 2);

    expect($query->uids()->all())->toBe([1]);
});

test('it iterates lazily in the requested UID order', function (string $order, array $uids) {
    $folder = new FakeFolder('INBOX', messages: new MessageCollection([
        new FakeMessage(10),
        new FakeMessage(2),
        new FakeMessage(1),
    ]));

    $messages = $folder->messages()->orderByUid($order)->lazy(2)
        ->map(fn (FakeMessage $message) => $message->uid());

    expect($messages->all())->toBe($uids);
})->with([
    ['asc', [1, 2, 10]],
    ['desc', [10, 2, 1]],
]);

test('it orders messages by uid', function () {
    $folder = new FakeFolder('INBOX', messages: new MessageCollection([
        new FakeMessage(2),
        new FakeMessage(1),
        new FakeMessage(3),
    ]));

    $query = new FakeMessageQuery($folder);

    $ascending = $query
        ->orderByUid()
        ->get()
        ->map(fn (FakeMessage $message) => $message->uid())
        ->all();

    $descending = $query
        ->orderByUid(ImapSortDirection::Descending)
        ->get()
        ->map(fn (FakeMessage $message) => $message->uid())
        ->all();

    expect($ascending)->toBe([1, 2, 3])
        ->and($descending)->toBe([3, 2, 1]);
});

test('cloned queries keep their own filters and sort criteria', function () {
    $folder = new FakeFolder('INBOX', messages: new MessageCollection([
        FakeMessage::make(1)->withSize(100)->withInternalDate(new DateTimeImmutable('2026-09-01')),
        FakeMessage::make(2)->withSize(100)->withInternalDate(new DateTimeImmutable('2026-09-02')),
        FakeMessage::make(3)->withSize(50),
    ]));

    $base = $folder->messages()->sortBy('size');
    $unseen = (clone $base)->sortBy('arrival', 'desc')->unseen();

    expect($base->toImap())->toBe('');
    expect($unseen->toImap())->toBe('UNSEEN');
    expect($base->uids()->all())->toBe([3, 1, 2]);
    expect($unseen->uids()->all())->toBe([3, 2, 1]);
});

test('arrival sorts by the internal date supplied when appending a message', function (): void {
    $folder = new FakeFolder('INBOX');
    $query = $folder->messages();

    $query->append('Subject: First', date: new DateTimeImmutable('2026-09-02 12:00:00 +0000'));
    $query->append('Subject: Imported', date: new DateTimeImmutable('2026-09-02 13:00:00 +0200'));

    expect($query->findOrFail(2)->data()->get(MessageData::internalDate()))->toBe('02-Sep-2026 13:00:00 +0200')
        ->and($folder->messages()->sortBy('arrival')->uids()->all())->toBe([2, 1])
        ->and($folder->messages()->sortBy('arrival', 'desc')->uids()->all())->toBe([1, 2]);
});

test('appending without an internal date uses the current time', function (): void {
    Carbon::withTestNow('2026-09-02 12:00:00', function (): void {
        $query = (new FakeFolder('INBOX'))->messages();
        $query->append('Subject: Today');

        expect($query->firstOrFail()->data()->get(MessageData::internalDate()))->toBe(Carbon::now()->format('d-M-Y H:i:s O'));
    });
});

test('undated fake messages sort together in mailbox order', function (): void {
    $folder = new FakeFolder('INBOX', messages: new MessageCollection([
        FakeMessage::make(3),
        FakeMessage::make(1)->withInternalDate(new DateTimeImmutable('1969-12-31 23:59:59 +0000')),
        FakeMessage::make(2),
    ]));

    expect($folder->messages()->sortBy('arrival')->uids()->all())->toBe([2, 3, 1])
        ->and($folder->messages()->sortBy('arrival', 'desc')->uids()->all())->toBe([1, 2, 3]);
});

test('equal arrival times respect subsequent sort criteria before mailbox order', function (): void {
    $date = new DateTimeImmutable('2026-09-02 12:00:00 +0000');
    $folder = new FakeFolder('INBOX', messages: new MessageCollection([
        FakeMessage::make(3)->withInternalDate($date)->withSize(50),
        FakeMessage::make(2)->withInternalDate($date)->withSize(50),
        FakeMessage::make(1)->withInternalDate($date)->withSize(100),
    ]));

    $query = $folder->messages()->sortBy('arrival', 'desc');

    expect($query->uids()->all())->toBe([1, 2, 3])
        ->and($query->sortBy('size')->uids()->all())->toBe([2, 3, 1]);
});

test('it applies server sort criteria', function () {
    $folder = new FakeFolder('INBOX', messages: new MessageCollection([
        FakeMessage::make(1)->withHeaders('Subject: Zebra'),
        FakeMessage::make(2)->withHeaders('Subject: Apple'),
    ]));

    $query = new FakeMessageQuery($folder);

    $uids = $query
        ->sortBy(ImapSortKey::Subject)
        ->get()
        ->map(fn (FakeMessage $message) => $message->uid())
        ->all();

    expect($uids)->toBe([2, 1]);
});

test('it sorts by the first recipient and treats a missing header as empty', function (string $header): void {
    $folder = new FakeFolder('INBOX', messages: new MessageCollection([
        FakeMessage::make(1)->withHeaders("{$header}: zoe@example.com, amy@example.com"),
        FakeMessage::make(2)->withHeaders('Subject: No recipients'),
        FakeMessage::make(3)->withHeaders("{$header}: ben@example.com"),
    ]));

    expect($folder->messages()->sortBy($header)->uids()->all())->toBe([2, 3, 1])
        ->and($folder->messages()->sortBy($header, 'desc')->uids()->all())->toBe([1, 3, 2]);
})->with(['To', 'Cc']);

test('it counts messages correctly', function () {
    $folder = new FakeFolder('INBOX', messages: new MessageCollection([
        new FakeMessage(1),
        new FakeMessage(2),
        new FakeMessage(3),
    ]));

    $query = new FakeMessageQuery($folder);

    expect($query->count())->toBe(3);
});

test('it checks whether the folder has messages', function () {
    $folder = new FakeFolder('INBOX');
    $messages = $folder->messages();

    expect($messages->exists())->toBeFalse();
    expect($messages->doesntExist())->toBeTrue();

    $folder->addMessage(new FakeMessage(1));

    expect($messages->exists())->toBeTrue();
    expect($messages->doesntExist())->toBeFalse();
});

test('it returns first message', function () {
    $folder = new FakeFolder('INBOX', messages: new MessageCollection([
        new FakeMessage(1),
        new FakeMessage(2),
    ]));

    $query = new FakeMessageQuery($folder);

    $first = $query->first();

    expect($first)->toBeInstanceOf(FakeMessage::class);
    expect($first->uid())->toBe(2);
});

test('it returns null when no messages exist for first()', function () {
    $folder = new FakeFolder('INBOX');
    $query = new FakeMessageQuery($folder);

    expect($query->first())->toBeNull();
});

test('it throws exception when no messages exist for firstOrFail()', function () {
    $folder = new FakeFolder('INBOX');
    $query = new FakeMessageQuery($folder);

    $query->firstOrFail();
})->throws(ItemNotFoundException::class);

test('it auto-increments uid when appending messages', function () {
    $folder = new FakeFolder('INBOX');
    $query = new FakeMessageQuery($folder);

    $result1 = $query->append('First message');
    expect($result1->uid())->toBe(1);

    $result2 = $query->append('Second message');
    expect($result2->uid())->toBe(2);

    $result3 = $query->append('Third message');
    expect($result3->uid())->toBe(3);

    expect($query->count())->toBe(3);
});

test('appending a raw message preserves its headers, body and flags', function (): void {
    $folder = new FakeFolder('INBOX');
    $raw = "Subject: Monday\r\n\r\nMeeting at noon\r\n\r\nBring notes.";

    $result = $folder->messages()->append($raw, ImapFlag::Seen);
    $message = $folder->messages()->findOrFail($result->uid());

    expect($message->subject())->toBe('Monday');
    expect($message->text())->toBe("Meeting at noon\r\n\r\nBring notes.");
    expect($message->isSeen())->toBeTrue();
    expect((string) $message)->toBe($raw);
});

test('appending a message stores its flags as strings', function (mixed $flags, array $expected): void {
    $folder = new FakeFolder('INBOX');

    $result = $folder->messages()->append('Hello world', $flags);

    expect($folder->messages()->findOrFail($result->uid())->flags())->toBe($expected);
})->with([
    'no flags' => [null, []],
    'single enum' => [ImapFlag::Seen, ['\\Seen']],
    'single string' => ['\\Seen', ['\\Seen']],
    'mixed flags' => [[ImapFlag::Flagged, 'custom'], ['\\Flagged', 'custom']],
]);

test('it continues auto-incrementing from last message uid', function () {
    $folder = new FakeFolder('INBOX', messages: new MessageCollection([
        new FakeMessage(5),
    ]));

    $query = new FakeMessageQuery($folder);

    $result = $query->append('New message');
    expect($result->uid())->toBe(6);
});

test('it does not reuse vanished message uids when appending', function () {
    $folder = new FakeFolder('INBOX', messages: new MessageCollection([
        new FakeMessage(5),
    ]));

    $folder->vanish(uid: 5, modSequence: 42);

    $query = new FakeMessageQuery($folder);

    expect($query->append('New message')->uid())->toBe(6);
});

test('it can find message by uid', function () {
    $folder = new FakeFolder('INBOX', messages: new MessageCollection([
        new FakeMessage(1),
        new FakeMessage(2),
        new FakeMessage(3),
    ]));

    $query = new FakeMessageQuery($folder);

    $message = $query->find(2);

    expect($message)->toBeInstanceOf(FakeMessage::class);
    expect($message->uid())->toBe(2);
});

test('it can find a message by sequence number', function () {
    $folder = new FakeFolder('INBOX', messages: new MessageCollection([
        new FakeMessage(30),
        new FakeMessage(10),
        new FakeMessage(20),
    ]));

    $query = new FakeMessageQuery($folder);

    expect($query->find(2, ImapIdentifier::SequenceNumber)?->uid())->toBe(20);
    expect($query->findOrFail(3, ImapIdentifier::SequenceNumber)->uid())->toBe(30);
    expect($query->find(4, ImapIdentifier::SequenceNumber))->toBeNull();
});

test('uidonly allows uid lookups but rejects sequence numbers', function () {
    $folder = new FakeFolder('INBOX', messages: new MessageCollection([new FakeMessage(42)]));
    $mailbox = FakeMailbox::make(folders: [$folder], capabilities: ['UIDONLY']);
    $mailbox->enable('UIDONLY');

    expect($folder->messages()->find(42)->uid())->toBe(42);
    expect(fn () => $folder->messages()->find(1, ImapIdentifier::SequenceNumber))
        ->toThrow(InvalidArgumentException::class, 'Message sequence numbers cannot be used after enabling UIDONLY.');
});

test('it returns null when message not found', function () {
    $folder = new FakeFolder('INBOX', [
        new FakeMessage(1),
        new FakeMessage(2),
    ]);

    $query = new FakeMessageQuery($folder);

    expect($query->find(999))->toBeNull();
});

test('it throws exception when message not found with findOrFail', function () {
    $folder = new FakeFolder('INBOX', messages: new MessageCollection([
        new FakeMessage(1),
        new FakeMessage(2),
    ]));

    $query = new FakeMessageQuery($folder);

    $query->findOrFail(999);
})->throws(ItemNotFoundException::class);

test('it can destroy messages by uid', function () {
    $folder = new FakeFolder('INBOX', messages: new MessageCollection([
        new FakeMessage(1),
        new FakeMessage(2),
        new FakeMessage(3),
    ]));

    $query = new FakeMessageQuery($folder);

    expect($query->count())->toBe(3);

    $query->destroy(2);

    expect($query->count())->toBe(2);
    expect($query->find(2))->toBeNull();
    expect($query->find(1))->not->toBeNull();
    expect($query->find(3))->not->toBeNull();
});

test('it can destroy multiple messages', function () {
    $folder = new FakeFolder('INBOX', messages: new MessageCollection([
        new FakeMessage(1),
        new FakeMessage(2),
        new FakeMessage(3),
        new FakeMessage(4),
    ]));

    $query = new FakeMessageQuery($folder);

    expect($query->count())->toBe(4);

    $query->destroy([1, 3]);

    expect($query->count())->toBe(2);
    expect($query->find(1))->toBeNull();
    expect($query->find(3))->toBeNull();
    expect($query->find(2))->not->toBeNull();
    expect($query->find(4))->not->toBeNull();
});

test('each breaks when callback returns false', function () {
    $folder = new FakeFolder('INBOX', messages: new MessageCollection([
        FakeMessage::make(1)->withBody('Message 1'),
        FakeMessage::make(2)->withBody('Message 2'),
        FakeMessage::make(3)->withBody('Message 3'),
        FakeMessage::make(4)->withBody('Message 4'),
        FakeMessage::make(5)->withBody('Message 5'),
    ]));

    $query = new FakeMessageQuery($folder);
    $processedUids = [];

    $query->each(function (FakeMessage $message) use (&$processedUids) {
        $processedUids[] = $message->uid();

        // Break after processing the third message
        if ($message->uid() === 3) {
            return false;
        }
    }, 2); // Use chunk size of 2

    // Should process messages 5, 4, and 3, then break
    expect($processedUids)->toBe([5, 4, 3]);
});

test('chunk resumes in query order and retains the full message count', function (): void {
    $folder = new FakeFolder('INBOX', messages: new MessageCollection([
        new FakeMessage(50),
        new FakeMessage(2),
        new FakeMessage(100),
        new FakeMessage(1),
        new FakeMessage(10),
    ]));

    $chunks = [];

    $folder->messages()->orderByUid()->chunk(function (MessageCollection $messages, int $page) use (&$chunks): void {
        $chunks[$page] = $messages->map->uid()->all();

        expect($messages->total())->toBe(5);
    }, chunkSize: 2, startChunk: 2);

    expect($chunks)->toBe([2 => [10, 50], 3 => [100]]);
});

test('each skips earlier chunks and restarts the index within each chunk', function (): void {
    $folder = new FakeFolder('INBOX', messages: new MessageCollection([
        new FakeMessage(1),
        new FakeMessage(2),
        new FakeMessage(3),
        new FakeMessage(4),
        new FakeMessage(5),
    ]));

    $processed = [];

    $folder->messages()->each(function (FakeMessage $message, int $key) use (&$processed): void {
        $processed[] = [$key, $message->uid()];
    }, chunkSize: 2, startChunk: 2);

    expect($processed)->toBe([[0, 3], [1, 2], [0, 1]]);
});

test('chunk breaks when callback returns false', function () {
    $folder = new FakeFolder('INBOX', messages: new MessageCollection([
        FakeMessage::make(1)->withBody('Message 1'),
        FakeMessage::make(2)->withBody('Message 2'),
        FakeMessage::make(3)->withBody('Message 3'),
        FakeMessage::make(4)->withBody('Message 4'),
        FakeMessage::make(5)->withBody('Message 5'),
    ]));

    $query = new FakeMessageQuery($folder);
    $processedChunks = [];

    $query->chunk(function (MessageCollection $messages, int $page) use (&$processedChunks) {
        $processedChunks[] = $page;

        // Break after processing the second chunk
        if ($page === 2) {
            return false;
        }
    }, 2); // Use chunk size of 2

    // Should process chunks 1 and 2, then break (chunk 3 should not be processed)
    expect($processedChunks)->toBe([1, 2]);
});

test('each processes all messages when callback never returns false', function () {
    $folder = new FakeFolder('INBOX', messages: new MessageCollection([
        FakeMessage::make(1)->withBody('Message 1'),
        FakeMessage::make(2)->withBody('Message 2'),
        FakeMessage::make(3)->withBody('Message 3'),
    ]));

    $query = new FakeMessageQuery($folder);
    $processedUids = [];

    $query->each(function (FakeMessage $message) use (&$processedUids) {
        $processedUids[] = $message->uid();
        // Never return false
    });

    // Should process all messages
    expect($processedUids)->toBe([3, 2, 1]);
});

test('chunk processes all chunks when callback never returns false', function () {
    $folder = new FakeFolder('INBOX', messages: new MessageCollection([
        FakeMessage::make(1)->withBody('Message 1'),
        FakeMessage::make(2)->withBody('Message 2'),
        FakeMessage::make(3)->withBody('Message 3'),
        FakeMessage::make(4)->withBody('Message 4'),
        FakeMessage::make(5)->withBody('Message 5'),
    ]));

    $query = new FakeMessageQuery($folder);
    $processedChunks = [];

    $query->chunk(function (MessageCollection $messages, int $page) use (&$processedChunks) {
        $processedChunks[] = $page;
        // Never return false
    }, 2); // Use chunk size of 2

    // Should process all chunks (1, 2, 3)
    expect($processedChunks)->toBe([1, 2, 3]);
});

it('requires a mailbox for cursor pagination', function () {
    $folder = new FakeFolder('INBOX');

    expect(fn () => $folder->messages()->cursorPaginate())
        ->toThrow(Exception::class, 'Folder has no mailbox.');
});

it('resumes cursor pagination through the fake query', function (string $order) {
    $folder = new FakeFolder('INBOX', messages: new MessageCollection([new FakeMessage(1), new FakeMessage(2), new FakeMessage(3), new FakeMessage(4)]), mailbox: FakeMailbox::make());
    $query = new FakeMessageQuery($folder);
    $first = $query->orderByUid($order)->cursorPaginate(2);

    $folder->setMessages(new MessageCollection([new FakeMessage(1), new FakeMessage(3), new FakeMessage(4), new FakeMessage(5)]));
    $second = (new FakeMessageQuery($folder))->orderByUid($order)->cursorPaginate(2, $first->nextCursor()->encode());

    expect($first->items()->map(fn (FakeMessage $message) => $message->uid())->all())
        ->toBe($order === 'asc' ? [1, 2] : [4, 3])
        ->and($second->items()->map(fn (FakeMessage $message) => $message->uid())->all())
        ->toBe($order === 'asc' ? [3, 4] : [1])
        ->and($second->hasMorePages())->toBeFalse();
})->with(['asc', 'desc']);

test('fake synchronization also returns no changes for an empty uid set', function () {
    $folder = new FakeFolder('INBOX', messages: new MessageCollection([new FakeMessage(7)]));

    $result = $folder->messages()->changesSince(0, [], vanished: true);

    expect($result->messages())->toBeEmpty();
    expect($result->vanishedUids()->all())->toBe([]);
});

test('fake synchronization rejects negative checkpoints for a non-empty uid set', function () {
    $folder = new FakeFolder('INBOX', messages: new MessageCollection([new FakeMessage(7)]));

    expect(fn () => $folder->messages()->changesSince(-1, [7]))
        ->toThrow(InvalidArgumentException::class);
});

test('fake synchronization returns messages that vanished after the checkpoint', function () {
    $folder = new FakeFolder(
        'INBOX',
        messages: new MessageCollection([new FakeMessage(3), new FakeMessage(4), new FakeMessage(6), new FakeMessage(7)]),
    );

    $folder
        ->vanish(uid: 3, modSequence: 43)
        ->vanish(uid: 4, modSequence: 42)
        ->vanish(uid: 6, modSequence: 44);

    $mailbox = FakeMailbox::make(folders: [$folder], capabilities: ['QRESYNC']);

    $mailbox->select($folder, options: new QuickResync(777, 42));

    $changes = $folder->messages()->changesSince(42, [3, 4, 6, 7], vanished: true);
    $laterChanges = $folder->messages()->changesSince(43, [3, 4, 6, 7], vanished: true);
    $withoutVanished = $folder->messages()->changesSince(42, [3, 4, 6, 7]);

    expect($changes->vanishedUids()->all())->toBe([3, 6]);
    expect($changes->vanished())->toHaveCount(1);
    expect($changes->vanished()[0]->earlier())->toBeTrue();
    expect($laterChanges->vanishedUids()->all())->toBe([6]);
    expect($withoutVanished->vanishedUids()->all())->toBe([]);
    expect($folder->messages()->get()->map(fn (FakeMessage $message) => $message->uid())->all())->toBe([7]);

    $filtered = $changes->vanished()->forMessageSet('6');

    expect(collect(unserialize(serialize($filtered)))->sole()->uids()->all())->toBe([6]);
});

test('fake synchronization returns only the configured fetch items', function (): void {
    $bodyStructure = parseBodyStructureResponse(
        '* 1 FETCH (UID 7 BODYSTRUCTURE ("text" "plain" NIL NIL NIL "7bit" 123 5))'
    );

    $folder = new FakeFolder('INBOX', messages: new MessageCollection([
        FakeMessage::make(7)
            ->withFlags([ImapFlag::Seen])
            ->withSize(123)
            ->withBodyStructure($bodyStructure)
            ->withModSequence(43),
    ]));

    FakeMailbox::make(folders: [$folder], capabilities: ['CONDSTORE']);

    $message = $folder->messages()
        ->only(MessageData::size(), MessageData::bodyStructure())
        ->changesSince(42, [7])
        ->messages()->first();

    expect($message->uid())->toBe(7)
        ->and($message->modSequence())->toBe(43)
        ->and($message->size())->toBe(123)
        ->and($message->bodyStructure())->toBe($bodyStructure)
        ->and($message->get('BODYSTRUCTURE'))->toBe(['text', 'plain', null, null, null, '7bit', '123', '5'])
        ->and($message->has('FLAGS'))->toBeFalse();
});

test('fake synchronization requires the advertised capability', function () {
    $folder = new FakeFolder('INBOX', messages: new MessageCollection([new FakeMessage(7)]));

    FakeMailbox::make(folders: [$folder]);

    expect(fn () => $folder->messages()->changesSince(42, [7]))
        ->toThrow(ImapCapabilityException::class);
});

test('fake vanished synchronization requires qresync to be enabled', function () {
    $folder = new FakeFolder('INBOX', messages: new MessageCollection([new FakeMessage(7)]));

    FakeMailbox::make(folders: [$folder], capabilities: ['QRESYNC']);

    expect(fn () => $folder->messages()->changesSince(42, [7], vanished: true))
        ->toThrow(ImapCapabilityException::class);
});
