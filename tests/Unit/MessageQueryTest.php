<?php

use DirectoryTree\Imap\Connection\ImapConnection;
use DirectoryTree\Imap\Connection\Streams\FakeStream;
use DirectoryTree\Imap\Enums\ImapIdentifier;
use DirectoryTree\Imap\Enums\ImapSortDirection;
use DirectoryTree\Imap\Enums\ImapSortKey;
use DirectoryTree\Imap\Exceptions\ImapCapabilityException;
use DirectoryTree\Imap\Exceptions\ImapCommandException;
use DirectoryTree\ImapEngine\Collections\MessageCollection;
use DirectoryTree\ImapEngine\Connection\CompiledSearch;
use DirectoryTree\ImapEngine\Connection\ImapQueryBuilder;
use DirectoryTree\ImapEngine\Connection\Wheres\BasicWhere;
use DirectoryTree\ImapEngine\Connection\Wheres\NestedWhere;
use DirectoryTree\ImapEngine\Enums\ImapFlag;
use DirectoryTree\ImapEngine\Folder;
use DirectoryTree\ImapEngine\Mailbox;
use DirectoryTree\ImapEngine\MessageData;
use DirectoryTree\ImapEngine\MessageInterface;
use DirectoryTree\ImapEngine\MessageQuery;
use Illuminate\Support\Collection;
use Illuminate\Support\ItemNotFoundException;
use Illuminate\Support\MultipleItemsFoundException;
use Tests\Support\ScriptedMailbox;

function query(?Mailbox $mailbox = null): MessageQuery
{
    return new MessageQuery(
        new Folder($mailbox ?? new Mailbox, 'test'),
        new ImapQueryBuilder
    );
}

test('count and existence checks request only the number of matches when supported', function (string $capabilities): void {
    $connection = ImapConnection::fake([
        "* PREAUTH [CAPABILITY {$capabilities}] Ready",
        'TAG1 OK SELECT completed',
        '* ESEARCH (TAG "TAG2") UID COUNT 1000000', 'TAG2 OK SEARCH completed',
        'TAG3 OK NOOP completed',
        '* ESEARCH (TAG "TAG4") UID COUNT 1', 'TAG4 OK SEARCH completed',
        'TAG5 OK NOOP completed',
        '* ESEARCH (TAG "TAG6") UID COUNT 0', 'TAG6 OK SEARCH completed',
    ]);
    $mailbox = Mailbox::make();
    $mailbox->connect($connection);

    $query = $mailbox->inbox()->messages()->unseen()->with(MessageData::text())->limit(1);

    expect($query->count())->toBe(1000000);
    expect($query->exists())->toBeTrue();
    expect($query->doesntExist())->toBeTrue();

    $connection->stream()->assertWritten('TAG2 UID SEARCH RETURN (COUNT) UNSEEN');
    $connection->stream()->assertWritten('TAG4 UID SEARCH RETURN (COUNT) UNSEEN');
    $connection->stream()->assertWritten('TAG6 UID SEARCH RETURN (COUNT) UNSEEN');
    $connection->stream()->assertNotWritten('FETCH');
})->with(['IMAP4rev1 ESEARCH', 'IMAP4rev2']);

test('counting leaves the same query ready to retrieve matching uids', function (): void {
    $connection = ImapConnection::fake([
        '* PREAUTH [CAPABILITY IMAP4rev1 ESEARCH] Ready',
        'TAG1 OK SELECT completed',
        '* ESEARCH (TAG "TAG2") UID COUNT 2', 'TAG2 OK SEARCH completed',
        'TAG3 OK NOOP completed',
        '* SEARCH 7 12', 'TAG4 OK SEARCH completed',
    ]);
    $mailbox = Mailbox::make();
    $mailbox->connect($connection);

    $query = $mailbox->inbox()->messages()->unseen();

    expect($query->count())->toBe(2);
    expect($query->uids()->all())->toBe([12, 7]);

    $connection->stream()->assertWritten('TAG2 UID SEARCH RETURN (COUNT) UNSEEN');
    $connection->stream()->assertWritten('TAG4 UID SEARCH UNSEEN');
});

test('existence checks use the current search criteria', function (string $response, bool $exists) {
    $stream = new FakeStream;
    $stream->open();
    $stream->feed([
        '* OK [CAPABILITY IMAP4rev1] Welcome to IMAP',
        'TAG1 OK [CAPABILITY IMAP4rev1] Logged in',
        'TAG2 OK SELECT completed',
        $response,
        'TAG3 OK SEARCH completed',
        'TAG4 OK NOOP completed',
        $response,
        'TAG5 OK SEARCH completed',
    ]);

    $mailbox = Mailbox::make();
    $mailbox->connect(new ImapConnection($stream));

    $messages = (new Folder($mailbox, 'INBOX'))->messages()->unseen()->with(MessageData::text());

    expect($messages->exists())->toBe($exists);
    expect($messages->doesntExist())->toBe(! $exists);
    $stream->assertWritten('TAG3 UID SEARCH UNSEEN');
    $stream->assertWritten('TAG4 NOOP');
    $stream->assertWritten('TAG5 UID SEARCH UNSEEN');
    $stream->assertNotWritten('UID FETCH');
})->with([
    'matching messages' => ['* SEARCH 42', true],
    'no matches' => ['* SEARCH', false],
]);

test('sole returns the only message still available to fetch', function () {
    $stream = new FakeStream;
    $stream->open();
    $stream->feed([
        '* OK [CAPABILITY IMAP4rev1] Welcome to IMAP',
        'TAG1 OK Logged in',
        'TAG2 OK SELECT completed',
        '* SEARCH 1 2 3',
        'TAG3 OK SEARCH completed',
        'TAG4 OK FETCH completed',
        '* 1 FETCH (UID 3 RFC822.SIZE 100)',
        'TAG5 OK FETCH completed',
    ]);

    $mailbox = Mailbox::make();
    $mailbox->connect(new ImapConnection($stream));

    $messages = (new Folder($mailbox, 'INBOX'))->messages()->unseen()->orderByUid()->with(MessageData::size())->limit(1, 2);

    expect($messages->sole()->uid())->toBe(3);
    expect($messages->getLimit())->toBe(1);
    expect($messages->getPage())->toBe(2);
    $stream->assertWritten('TAG3 UID SEARCH UNSEEN');
});

test('sole throws when there are no matching messages', function () {
    $stream = new FakeStream;
    $stream->open();
    $stream->feed([
        '* OK [CAPABILITY IMAP4rev1] Welcome to IMAP',
        'TAG1 OK Logged in',
        'TAG2 OK SELECT completed',
        '* SEARCH',
        'TAG3 OK SEARCH completed',
    ]);

    $mailbox = Mailbox::make();
    $mailbox->connect(new ImapConnection($stream));

    $messages = (new Folder($mailbox, 'INBOX'))->messages()->with(MessageData::size());

    expect(fn () => $messages->sole())->toThrow(ItemNotFoundException::class);
    $stream->assertNotWritten('UID FETCH');
});

test('sole throws after finding two matching messages', function () {
    $stream = new FakeStream;
    $stream->open();
    $stream->feed([
        '* OK [CAPABILITY IMAP4rev1] Welcome to IMAP',
        'TAG1 OK Logged in',
        'TAG2 OK SELECT completed',
        '* SEARCH 1 2 3',
        'TAG3 OK SEARCH completed',
        '* 1 FETCH (UID 1 RFC822.SIZE 100)',
        '* 2 FETCH (UID 2 RFC822.SIZE 200)',
        'TAG4 OK FETCH completed',
    ]);

    $mailbox = Mailbox::make();
    $mailbox->connect(new ImapConnection($stream));

    $messages = (new Folder($mailbox, 'INBOX'))->messages()->orderByUid()->with(MessageData::size());

    expect(fn () => $messages->sole())->toThrow(MultipleItemsFoundException::class);
    $stream->assertWritten('TAG4 UID FETCH 1:2 (RFC822.SIZE)');
    $stream->assertNotWritten('UID FETCH');
});

test('find fetches the requested attributes by uid in one command', function (): void {
    $connection = ImapConnection::fake([
        '* OK [CAPABILITY IMAP4rev1] Welcome', 'TAG1 OK Logged in',
        'TAG2 OK SELECT completed',
        '* 1 FETCH (UID 41 FLAGS () RFC822.SIZE 100)',
        '* 2 FETCH (UID 42 FLAGS (\\Seen) RFC822.SIZE 200)',
        'TAG3 OK FETCH completed',
    ]);

    $mailbox = new Mailbox;
    $mailbox->connect($connection);
    $folder = new Folder($mailbox, 'INBOX');

    $message = $folder->messages()->with(MessageData::flags(), MessageData::size())->find(42);

    expect($message->uid())->toBe(42);
    expect($message->flags())->toBe(['\\Seen']);
    expect($message->size())->toBe(200);
    $connection->stream()->assertWritten('TAG3 UID FETCH 42 (FLAGS RFC822.SIZE)');
    $connection->stream()->assertNotWritten('FETCH');
});

test('find or fail refreshes the selected folder and throws when the requested uid is missing', function (): void {
    $connection = ImapConnection::fake([
        '* OK [CAPABILITY IMAP4rev1] Welcome', 'TAG1 OK Logged in',
        'TAG2 OK SELECT completed',
        'TAG3 OK NOOP completed',
        'TAG4 OK FETCH completed',
    ]);

    $mailbox = new Mailbox;
    $mailbox->connect($connection);
    $folder = new Folder($mailbox, 'INBOX');
    $folder->select();

    $query = $folder->messages()->with(MessageData::flags());

    expect(fn (): MessageInterface => $query->findOrFail(42))->toThrow(ItemNotFoundException::class);
    $connection->stream()->assertWritten('TAG3 NOOP');
    $connection->stream()->assertWritten('TAG4 UID FETCH 42 (FLAGS)');
    $connection->stream()->assertNotWritten('FETCH');
});

test('find resolves a sequence number before fetching attributes by uid', function (): void {
    $connection = ImapConnection::fake([
        '* PREAUTH [CAPABILITY IMAP4rev1] Ready', 'TAG1 OK SELECT completed',
        '* SEARCH 42', 'TAG2 OK SEARCH completed',
        '* 1 FETCH (FLAGS (\\Seen) UID 42)', 'TAG3 OK FETCH completed',
    ]);
    $mailbox = Mailbox::make();
    $mailbox->connect($connection);

    $message = $mailbox->inbox()->messages()->with(MessageData::flags())->find(1, ImapIdentifier::SequenceNumber);

    expect($message->uid())->toBe(42);
    expect($message->flags())->toBe(['\\Seen']);
    $connection->stream()->assertWritten('TAG2 UID SEARCH 1');
    $connection->stream()->assertWritten('TAG3 UID FETCH 42 (FLAGS)');
});

test('find uses the leading uid of a uidfetch response', function () {
    $connection = ImapConnection::fake([
        '* PREAUTH [CAPABILITY IMAP4rev1 ENABLE UIDONLY] Ready',
        '* ENABLED UIDONLY', 'TAG1 OK ENABLE completed',
        'TAG2 OK SELECT completed',
        '* 42 UIDFETCH (FLAGS (\\Seen))', 'TAG3 OK FETCH completed',
        'TAG4 OK NOOP completed',
    ]);
    $mailbox = Mailbox::make();
    $mailbox->connect($connection);
    $mailbox->enable('UIDONLY');

    $query = $mailbox->inbox()->messages()->with(MessageData::flags());
    $message = $query->findOrFail(42);

    expect($message->uid())->toBe(42);
    expect($message->flags())->toBe(['\\Seen']);
    expect($message->data()->sequenceNumber())->toBeNull();
    expect($message->toArray())->toMatchArray(['UID' => 42, 'FLAGS' => ['\\Seen']]);
    expect(json_decode(json_encode($message), true))->toBe($message->toArray());
    $connection->stream()->assertWritten('TAG3 UID FETCH 42 (FLAGS)');

    expect(fn () => $query->find(1, ImapIdentifier::SequenceNumber))
        ->toThrow(InvalidArgumentException::class, 'Message sequence numbers cannot be used after enabling UIDONLY.');
    $connection->stream()->assertNotWritten('UID SEARCH');
});

test('find returns null when no message matches the sequence number', function (): void {
    $connection = ImapConnection::fake([
        '* PREAUTH [CAPABILITY IMAP4rev1] Ready', 'TAG1 OK SELECT completed',
        '* SEARCH', 'TAG2 OK SEARCH completed',
    ]);
    $mailbox = Mailbox::make();
    $mailbox->connect($connection);

    expect($mailbox->inbox()->messages()->find(5, ImapIdentifier::SequenceNumber))->toBeNull();
    $connection->stream()->assertWritten('TAG2 UID SEARCH 5');
    $connection->stream()->assertNotWritten('FETCH');
});

test('sequence number lookups propagate search failures', function (string $method, string $response): void {
    $connection = ImapConnection::fake([
        '* PREAUTH [CAPABILITY IMAP4rev1] Ready', 'TAG1 OK SELECT completed',
        $response,
    ]);
    $mailbox = Mailbox::make();
    $mailbox->connect($connection);
    $query = $mailbox->inbox()->messages();

    expect(fn (): ?MessageInterface => $query->{$method}(5, ImapIdentifier::SequenceNumber))
        ->toThrow(ImapCommandException::class, $response);
    $connection->stream()->assertWritten('TAG2 UID SEARCH 5');
})->with([
    ['find', 'TAG2 NO [UNAVAILABLE] Mailbox temporarily unavailable'],
    ['findOrFail', 'TAG2 BAD Invalid message sequence number'],
]);

test('find propagates a failed uid fetch', function () {
    $connection = ImapConnection::fake([
        '* PREAUTH Ready', 'TAG1 OK SELECT completed',
        'TAG2 NO Mailbox unavailable',
    ]);
    $mailbox = Mailbox::make();
    $mailbox->connect($connection);

    expect(fn () => $mailbox->inbox()->messages()->find(5))
        ->toThrow(ImapCommandException::class, 'Mailbox unavailable');
    $connection->stream()->assertWritten('TAG2 UID FETCH 5 (UID)');
});

test('find returns null when fetch returns no messages', function () {
    $stream = new FakeStream;
    $stream->open();
    $stream->feed([
        '* OK [CAPABILITY IMAP4rev1] Welcome to IMAP',
        'TAG1 OK Logged in',
        'TAG2 OK SELECT completed',
        'TAG3 OK FETCH completed',
    ]);

    $mailbox = Mailbox::make();
    $mailbox->connect(new ImapConnection($stream));

    $query = new MessageQuery(new Folder($mailbox, 'INBOX'), new ImapQueryBuilder);

    expect($query->find(42))->toBeNull();
});

test('find or fail throws when fetch returns no messages', function () {
    $stream = new FakeStream;
    $stream->open();
    $stream->feed([
        '* OK [CAPABILITY IMAP4rev1] Welcome to IMAP',
        'TAG1 OK Logged in',
        'TAG2 OK SELECT completed',
        'TAG3 OK FETCH completed',
    ]);

    $mailbox = Mailbox::make();
    $mailbox->connect(new ImapConnection($stream));

    $query = new MessageQuery(new Folder($mailbox, 'INBOX'), new ImapQueryBuilder);

    expect(fn () => $query->findOrFail(42))->toThrow(ItemNotFoundException::class);
});

test('uids returns the matching messages in query order', function (string $response, array $expected) {
    $connection = ImapConnection::fake([
        '* OK [CAPABILITY IMAP4rev1] Welcome', 'TAG1 OK Logged in',
        'TAG2 OK SELECT completed',
        $response, 'TAG3 OK SEARCH completed',
    ]);
    $mailbox = new Mailbox;
    $mailbox->connect($connection);

    expect(query($mailbox)->uids()->all())->toBe($expected);
    $connection->stream()->assertWritten('TAG3 UID SEARCH ALL');
    $connection->disconnect();
})->with([
    'plain search' => ['* SEARCH 2 3 4 8', [8, 4, 3, 2]],
    'compact ranges' => ['* ESEARCH (TAG "TAG3") UID ALL 2:4,8', [8, 4, 3, 2]],
    'other return items' => ['* esearch (tag "TAG3") uid count 3 all 12,5:4 max 12', [12, 5, 4]],
    'nested extension data' => ['* ESEARCH (TAG "TAG3") UID X-INFO (ALL 99) ALL 7:8', [8, 7]],
    'no matches' => ['* ESEARCH (TAG "TAG3") UID', []],
    'zero count' => ['* ESEARCH (TAG "TAG3") UID COUNT 0', []],
]);

test('search sends international text with the appropriate session charset', function (string $capabilities, ?string $enabled, string $charset) {
    $stream = new FakeStream;
    $stream->open();
    $stream->feed([
        '* OK [CAPABILITY IMAP4rev1] Welcome to IMAP',
        "TAG1 OK [CAPABILITY {$capabilities}] Logged in",
        ...($enabled ? ['* ENABLED '.$enabled, 'TAG2 OK ENABLE completed'] : []),
        ($enabled ? 'TAG3' : 'TAG2').' OK SELECT completed',
        '+ Ready for literal',
        $enabled === 'IMAP4REV2' ? '* ESEARCH (TAG "TAG4") UID ALL 42' : '* SEARCH 42',
        ($enabled ? 'TAG4' : 'TAG3').' OK SEARCH completed',
    ]);

    $mailbox = Mailbox::make();
    $mailbox->connect(new ImapConnection($stream));

    if ($enabled) {
        $mailbox->enable($enabled);
    }

    $query = new MessageQuery(new Folder($mailbox, 'INBOX'), new ImapQueryBuilder);

    expect($query->subject('café')->get()->first()->uid())->toBe(42);

    $tag = $enabled ? 'TAG4' : 'TAG3';
    $stream->assertWritten("{$tag} UID SEARCH {$charset}SUBJECT {5}");
    $stream->assertWritten('café');
})->with([
    'rev1' => ['IMAP4rev1', null, 'CHARSET UTF-8 '],
    'UTF-8 advertised' => ['IMAP4rev1 ENABLE UTF8=ACCEPT', null, 'CHARSET UTF-8 '],
    'UTF-8 enabled' => ['IMAP4rev1 ENABLE UTF8=ACCEPT', 'UTF8=ACCEPT', ''],
    'rev2 only' => ['IMAP4rev2', null, ''],
    'dual-version server' => ['IMAP4rev1 IMAP4rev2 ENABLE', null, 'CHARSET UTF-8 '],
    'rev2 enabled' => ['IMAP4rev1 IMAP4rev2 ENABLE', 'IMAP4REV2', ''],
]);

test('search uses the replacement session to determine the charset after a disconnect during NOOP', function (): void {
    $first = ImapConnection::fake([
        '* PREAUTH [CAPABILITY IMAP4rev1 ENABLE UTF8=ACCEPT] Ready',
        '* ENABLED UTF8=ACCEPT', 'TAG1 OK ENABLE completed',
        'TAG2 OK SELECT completed',
        '* BYE Closing', 'TAG3 OK NOOP completed',
    ]);
    $second = ImapConnection::fake([
        '* PREAUTH [CAPABILITY IMAP4rev1] Ready',
        'TAG1 OK SELECT completed',
        '+ Ready for literal',
        '* SEARCH 42', 'TAG2 OK SEARCH completed',
    ]);
    $mailbox = new ScriptedMailbox($first, $second);
    $mailbox->enable('UTF8=ACCEPT');
    $inbox = $mailbox->inbox();
    $inbox->select();

    expect($inbox->messages()->subject('café')->uids()->all())->toBe([42]);
    $first->stream()->assertWritten('TAG3 NOOP');
    $second->stream()->assertWritten('TAG2 UID SEARCH CHARSET UTF-8 SUBJECT {5}');
    $second->stream()->assertWritten('café');
});

test('sort sends international search literals using UTF-8', function () {
    $stream = new FakeStream;
    $stream->open();
    $stream->feed([
        '* OK [CAPABILITY IMAP4rev1] Welcome to IMAP',
        'TAG1 OK Logged in',
        '* CAPABILITY IMAP4rev1 SORT',
        'TAG2 OK CAPABILITY completed',
        'TAG3 OK SELECT completed',
        '+ Ready for literal',
        '* SORT 42',
        'TAG4 OK SORT completed',
    ]);

    $mailbox = Mailbox::make();
    $mailbox->connect(new ImapConnection($stream));
    $query = new MessageQuery(new Folder($mailbox, 'INBOX'), new ImapQueryBuilder);

    expect($query->subject('日本語')->sortBy(ImapSortKey::Subject)->get()->first()->uid())->toBe(42);

    $stream->assertWritten('TAG4 UID SORT (SUBJECT) UTF-8 SUBJECT {9}');
    $stream->assertWritten('日本語');
});

test('passthru', function () {
    $query = query();

    expect($query->toImap())->toBe('');
    expect($query->isEmpty())->toBeTrue();
    expect($query->subject('hello')->compile()->parts)->toBe(['SUBJECT ', '"hello"']);
    $query->orWhere(fn (ImapQueryBuilder $nested) => $nested->seen());

    [$basic, $nested] = $query->getWheres();

    expect($basic)->toBeInstanceOf(BasicWhere::class);
    expect($basic->value)->toBe('hello');
    expect($basic->isOr())->toBeFalse();
    expect($nested)->toBeInstanceOf(NestedWhere::class);
    expect($nested->query->toImap())->toBe('SEEN');
    expect($nested->isOr())->toBeTrue();
});

test('compiling an unfiltered query defaults to ALL without changing its filters', function () {
    $query = query();

    expect($query->compile()->parts)->toBe(['ALL']);
    expect($query->isEmpty())->toBeTrue();
    expect($query->orWhere('unseen')->compile()->parts)->toBe(['UNSEEN']);
});

test('search and sort use custom query compilation', function () {
    $stream = new FakeStream;
    $stream->open();
    $stream->feed([
        '* OK [CAPABILITY IMAP4rev1] Welcome to IMAP',
        'TAG1 OK Logged in',
        'TAG2 OK SELECT completed',
        '* CAPABILITY IMAP4rev1 SORT',
        'TAG3 OK CAPABILITY completed',
        '* SEARCH',
        'TAG4 OK SEARCH completed',
        'TAG5 OK NOOP completed',
        '* SORT',
        'TAG6 OK SORT completed',
    ]);

    $mailbox = Mailbox::make();
    $mailbox->connect(new ImapConnection($stream));

    $builder = new class extends ImapQueryBuilder
    {
        public function compile(): CompiledSearch
        {
            $query = parent::compile();

            return new CompiledSearch([...$query->parts, ' UNSEEN'], $query->charset);
        }
    };

    $query = new MessageQuery(new Folder($mailbox, 'test'), $builder);
    $query->where(fn (ImapQueryBuilder $nested) => $nested->seen())->count();
    $query->sortBy('date')->get();

    $stream->assertWritten("TAG4 UID SEARCH SEEN UNSEEN UNSEEN\r\n");
    $stream->assertWritten("TAG6 UID SORT (DATE) UTF-8 SEEN UNSEEN UNSEEN\r\n");
});

test('search and sort preserve literals in custom query compilation', function () {
    $stream = new FakeStream;
    $stream->open();
    $stream->feed([
        '* OK [CAPABILITY IMAP4rev1] Welcome to IMAP',
        'TAG1 OK Logged in',
        'TAG2 OK SELECT completed',
        '* CAPABILITY IMAP4rev1 SORT',
        'TAG3 OK CAPABILITY completed',
        '+ Ready for subject',
        '+ Ready for body',
        '* SEARCH',
        'TAG4 OK SEARCH completed',
        'TAG5 OK NOOP completed',
        '+ Ready for subject',
        '+ Ready for body',
        '* SORT',
        'TAG6 OK SORT completed',
    ]);

    $mailbox = Mailbox::make();
    $mailbox->connect(new ImapConnection($stream));

    $builder = new class extends ImapQueryBuilder
    {
        public function compile(): CompiledSearch
        {
            $query = parent::compile();

            return new CompiledSearch([...$query->parts, ' UNSEEN'], $query->charset);
        }
    };

    $query = new MessageQuery(new Folder($mailbox, 'test'), $builder);
    $query->subject('café')->orWhere('body', "line {3}\r\nend");

    expect($query->toImap())->toBe("OR (SUBJECT {5}\r\ncafé) (BODY {13}\r\nline {3}\r\nend) UNSEEN");
    $query->count();
    $query->sortBy('date')->get();

    $stream->assertWritten("TAG4 UID SEARCH CHARSET UTF-8 OR (SUBJECT {5}\r\n");
    $stream->assertWritten("café) (BODY {13}\r\n");
    $stream->assertWritten("line {3}\r\nend) UNSEEN\r\n");

    $stream->assertWritten("TAG6 UID SORT (DATE) UTF-8 OR (SUBJECT {5}\r\n");
    $stream->assertWritten("café) (BODY {13}\r\n");
    $stream->assertWritten("line {3}\r\nend) UNSEEN\r\n");
});

test('the compiled search keeps the charset separate from the criteria', function () {
    $query = new MessageQuery(new Folder(new Mailbox, 'INBOX'), new ImapQueryBuilder);

    $compiled = $query->subject('café')->compile();
    $criteria = $compiled->criteria();

    expect($compiled->charset)->toBe('UTF-8');
    expect($criteria)->toHaveCount(1);
    expect($criteria[0]->parts)->toBe([
        'SUBJECT ', ['{5}', 'café'],
    ]);
});

test('where', function () {
    $query = query()
        ->where('subject', 'hello')
        ->toImap();

    expect($query)->toBe('SUBJECT "hello"');
});

test('message id forwards to query builder', function () {
    $query = query();

    expect($query->messageId('unique-message-id@server.example.com'))->toBe($query);
    expect($query->toImap())->toBe('HEADER MESSAGE-ID "unique-message-id@server.example.com"');
});

test('fetching flags preserves the integer uid in message JSON', function (): void {
    $connection = ImapConnection::fake([
        '* OK [CAPABILITY IMAP4rev1] Welcome', 'TAG1 OK Logged in',
        'TAG2 OK SELECT completed',
        '* SEARCH 7', 'TAG3 OK SEARCH completed',
        'TAG4 OK NOOP completed',
        '* SEARCH 7', 'TAG5 OK SEARCH completed',
        '* 1 FETCH (UID 7 FLAGS ())', 'TAG6 OK FETCH completed',
    ]);
    $mailbox = Mailbox::make();
    $mailbox->connect($connection);

    $query = query($mailbox);
    $message = $query->firstOrFail();
    $withFlags = $query->with(MessageData::flags())->firstOrFail();

    expect(json_decode(json_encode($message), true))->toBe(['UID' => 7]);
    expect(json_decode(json_encode($withFlags), true))->toBe(['UID' => 7, 'FLAGS' => []]);
});

test('the same fetch items can request and read a message preview and size', function () {
    $connection = ImapConnection::fake([
        '* OK [CAPABILITY IMAP4rev1] Welcome', 'TAG1 OK Logged in',
        'TAG2 OK SELECT completed',
        '* SEARCH 7', 'TAG3 OK SEARCH completed',
        '* 1 FETCH (UID 7 BODY[TEXT]<2> "cdef" RFC822.SIZE 1024)',
        'TAG4 OK FETCH completed',
    ]);
    $mailbox = new Mailbox;
    $mailbox->connect($connection);

    $preview = MessageData::text()->partial(2, 4);
    $size = MessageData::size();

    $message = query($mailbox)->with($preview, $size)->firstOrFail();

    expect($message->data()->has($preview))->toBeTrue();
    expect($message->data()->get($preview))->toBe('cdef');
    expect($message->data()->get($size))->toBe(1024);
    expect($message->data()->has(MessageData::text()))->toBeFalse();
    expect($message->data()->get(MessageData::text(), 'missing'))->toBe('missing');

    $connection->stream()->assertWritten('TAG4 UID FETCH 7 (BODY.PEEK[TEXT]<2.4> RFC822.SIZE)');
    $connection->disconnect();
});

test('fetch items can be added and removed', function () {
    $stream = new FakeStream;
    $stream->open();

    $stream->feed([
        '* OK [CAPABILITY IMAP4rev1] Welcome to IMAP',
        'TAG1 OK Logged in',
        'TAG2 OK SELECT completed',
        '* SEARCH 1',
        'TAG3 OK UID SEARCH completed',
        '* 1 FETCH (UID 1 RFC822.SIZE 1024)',
        'TAG4 OK UID FETCH completed',
    ]);

    $mailbox = Mailbox::make();
    $mailbox->connect(new ImapConnection($stream));

    query($mailbox)
        ->with(MessageData::flags(), MessageData::size(), MessageData::headers())
        ->without(MessageData::flags(), MessageData::section('header'))
        ->get();

    $stream->assertWritten('TAG4 UID FETCH 1 (RFC822.SIZE)');
});

test('equivalent fetch items use the last requested options', function (): void {
    $connection = ImapConnection::fake([
        '* PREAUTH Ready', 'TAG1 OK SELECT completed',
        '* 1 FETCH (UID 7 BODY[HEADER] "Subject: Hello")', 'TAG2 OK FETCH completed',
    ]);
    $mailbox = Mailbox::make();
    $mailbox->connect($connection);

    query($mailbox)
        ->with(MessageData::section('header')->markAsRead())
        ->with(MessageData::headers())
        ->findOrFail(7);

    $connection->stream()->assertWritten('TAG2 UID FETCH 7 (BODY.PEEK[HEADER])');
});

test('fetch items can be replaced', function () {
    $stream = new FakeStream;
    $stream->open();

    $stream->feed([
        '* OK [CAPABILITY IMAP4rev1] Welcome to IMAP',
        'TAG1 OK Logged in',
        'TAG2 OK SELECT completed',
        '* SEARCH 1',
        'TAG3 OK UID SEARCH completed',
        '* 1 FETCH (UID 1 BODY[HEADER] {0}',
        '',
        ' BODY[TEXT] {0}',
        '',
        ')',
        'TAG4 OK UID FETCH completed',
    ]);

    $mailbox = Mailbox::make();
    $mailbox->connect(new ImapConnection($stream));

    query($mailbox)
        ->with(MessageData::flags())
        ->only(MessageData::headers(), MessageData::text())
        ->get();

    $stream->assertWritten('TAG4 UID FETCH 1 (BODY.PEEK[HEADER] BODY.PEEK[TEXT])');
});

test('destroy', function () {
    $stream = new FakeStream;
    $stream->open();

    $stream->feed([
        '* OK [CAPABILITY IMAP4rev1] Welcome to IMAP',
        'TAG1 OK Logged in',
        'TAG2 OK SELECT completed',
        'TAG3 OK UID STORE completed',
    ]);

    $mailbox = Mailbox::make();

    $mailbox->connect(new ImapConnection($stream));

    query($mailbox)->destroy(1);

    $stream->assertWritten('TAG3 UID STORE 1 +FLAGS.SILENT (\Deleted)');
});

test('destroy with multiple messages', function () {
    $stream = new FakeStream;
    $stream->open();

    $stream->feed([
        '* OK [CAPABILITY IMAP4rev1] Welcome to IMAP',
        'TAG1 OK Logged in',
        'TAG2 OK SELECT completed',
        'TAG3 OK UID STORE completed',
    ]);

    $mailbox = Mailbox::make();

    $mailbox->connect(new ImapConnection($stream));

    query($mailbox)->destroy([1, 2, 3]);

    $stream->assertWritten('TAG3 UID STORE 1:3 +FLAGS.SILENT (\Deleted)');
});

test('destroy with expunge only expunges the given messages', function (string $capabilities) {
    $stream = new FakeStream;
    $stream->open();

    $stream->feed([
        '* OK [CAPABILITY IMAP4rev1] Welcome to IMAP',
        'TAG1 OK Logged in',
        "* CAPABILITY $capabilities",
        'TAG2 OK CAPABILITY completed',
        'TAG3 OK SELECT completed',
        'TAG4 OK UID STORE completed',
        'TAG5 OK UID EXPUNGE completed',
    ]);

    $mailbox = Mailbox::make();

    $mailbox->connect(new ImapConnection($stream));

    query($mailbox)->destroy([1, 2, 3], expunge: true);

    $stream->assertWritten('TAG4 UID STORE 1:3 +FLAGS.SILENT (\Deleted)');
    $stream->assertWritten('TAG5 UID EXPUNGE 1:3');
})->with(['IMAP4rev1 UIDPLUS', 'IMAP4rev2']);

test('destroy with expunge leaves the requested UIDs untouched when UIDPLUS is unavailable', function () {
    $connection = ImapConnection::fake([
        '* OK [CAPABILITY IMAP4rev1] Welcome', 'TAG1 OK Logged in',
        '* CAPABILITY IMAP4rev1 IMAP4rev2 ENABLE', 'TAG2 OK CAPABILITY completed',
        'TAG3 OK SELECT completed',
        'TAG4 OK STORE completed',
        'TAG5 BAD Unknown UID EXPUNGE command',
    ]);
    $mailbox = new Mailbox;
    $mailbox->connect($connection);
    $mailbox->capabilities();

    expect(fn () => query($mailbox)->destroy([2, 7], expunge: true))->toThrow(ImapCapabilityException::class, 'UIDPLUS');
    $connection->stream()->assertNotWritten('STORE');
    $connection->stream()->assertNotWritten('EXPUNGE');
    $connection->disconnect();
});

test('destroy stops before storing flags if the original folder cannot be reselected', function () {
    $connection = ImapConnection::fake([
        '* OK [CAPABILITY IMAP4rev1] Welcome', 'TAG1 OK Logged in',
        'TAG2 OK SELECT completed',
        'TAG3 OK SELECT completed',
        '* CAPABILITY IMAP4rev1 UIDPLUS', 'TAG4 OK CAPABILITY completed',
        'TAG5 NO Folder no longer exists',
    ]);
    $mailbox = new Mailbox;
    $mailbox->connect($connection);

    $archive = new Folder($mailbox, 'Archive');
    $archive->select();
    $query = $archive->messages();
    (new Folder($mailbox, 'INBOX'))->select();

    expect(fn () => $query->destroy(42, expunge: true))->toThrow(ImapCommandException::class);

    $connection->stream()->assertWritten('TAG5 SELECT "Archive"');
    $connection->stream()->assertNotWritten('STORE');
    $connection->stream()->assertNotWritten('EXPUNGE');
});

test('orderByUid returns messages in ascending UID order', function () {
    $stream = new FakeStream;
    $stream->open();

    $stream->feed([
        '* OK [CAPABILITY IMAP4rev1] Welcome to IMAP',
        'TAG1 OK Logged in',
        'TAG2 OK SELECT completed',
        '* SEARCH 3 1 2',
        'TAG3 OK UID SEARCH completed',
    ]);

    $mailbox = Mailbox::make();
    $mailbox->connect(new ImapConnection($stream));

    $uids = query($mailbox)->orderByUid()->get()->map(
        fn (MessageInterface $message) => $message->uid()
    )->all();

    expect($uids)->toBe([1, 2, 3]);
});

test('orderByUid returns messages in descending UID order', function () {
    $stream = new FakeStream;
    $stream->open();

    $stream->feed([
        '* OK [CAPABILITY IMAP4rev1] Welcome to IMAP',
        'TAG1 OK Logged in',
        'TAG2 OK SELECT completed',
        '* SEARCH 2 3 1',
        'TAG3 OK UID SEARCH completed',
    ]);

    $mailbox = Mailbox::make();
    $mailbox->connect(new ImapConnection($stream));

    $uids = query($mailbox)->orderByUid(ImapSortDirection::Descending)->get()->map(
        fn (MessageInterface $message) => $message->uid()
    )->all();

    expect($uids)->toBe([3, 2, 1]);
});

test('orderByUid returns query instance for chaining', function () {
    $query = query();

    expect($query->orderByUid())->toBe($query);
});

test('orderByUid fails with incorrect string direction', function () {
    query()->orderByUid('invalid');
})->throws(ValueError::class);

test('each breaks when callback returns false', function () {
    $stream = new FakeStream;
    $stream->open();

    $stream->feed([
        '* OK [CAPABILITY IMAP4rev1] Welcome to IMAP',
        'TAG1 OK Logged in',
        'TAG2 OK SELECT completed',
        '* SEARCH 1 2 3 4 5',
        'TAG3 OK SEARCH completed',
        '* 5 FETCH (UID 5 FLAGS () BODY[HEADER] {0}',
        '',
        ' BODY[TEXT] {0}',
        '',
        ')',
        '* 4 FETCH (UID 4 FLAGS () BODY[HEADER] {0}',
        '',
        ' BODY[TEXT] {0}',
        '',
        ')',
        'TAG4 OK FETCH completed',
    ]);

    $mailbox = Mailbox::make();
    $mailbox->connect(new ImapConnection($stream));

    $processedUids = [];

    query($mailbox)->each(function (MessageInterface $message) use (&$processedUids) {
        $processedUids[] = $message->uid();

        // Break after processing the first message (which will be UID 5 due to desc order)
        if ($message->uid() === 5) {
            return false;
        }
    }, 2); // Use chunk size of 2

    // Should only process the first message (UID 5 due to desc order)
    expect($processedUids)->toBe([5]);
});

test('chunk breaks when callback returns false', function () {
    $stream = new FakeStream;
    $stream->open();

    $stream->feed([
        '* OK [CAPABILITY IMAP4rev1] Welcome to IMAP',
        'TAG1 OK Logged in',
        'TAG2 OK SELECT completed',
        '* SEARCH 1 2 3 4 5',
        'TAG3 OK SEARCH completed',
        '* 5 FETCH (UID 5 FLAGS () BODY[HEADER] {0}',
        '',
        ' BODY[TEXT] {0}',
        '',
        ')',
        '* 4 FETCH (UID 4 FLAGS () BODY[HEADER] {0}',
        '',
        ' BODY[TEXT] {0}',
        '',
        ')',
        'TAG4 OK FETCH completed',
        '* 3 FETCH (UID 3 FLAGS () BODY[HEADER] {0}',
        '',
        ' BODY[TEXT] {0}',
        '',
        ')',
        '* 2 FETCH (UID 2 FLAGS () BODY[HEADER] {0}',
        '',
        ' BODY[TEXT] {0}',
        '',
        ')',
        'TAG5 OK FETCH completed',
    ]);

    $mailbox = Mailbox::make();
    $mailbox->connect(new ImapConnection($stream));

    $processedChunks = [];

    query($mailbox)->chunk(function (MessageCollection $messages, int $page) use (&$processedChunks) {
        $processedChunks[] = $page;

        // Break after processing the first chunk
        if ($page === 1) {
            return false;
        }
    }, 2); // Use chunk size of 2

    // Should only process the first chunk (page 1)
    expect($processedChunks)->toBe([1]);
});

test('append with single flag converts to array', function (mixed $flag) {
    $stream = new FakeStream;
    $stream->open();

    $stream->feed([
        '* OK [CAPABILITY IMAP4rev1] Welcome to IMAP',
        'TAG1 OK Logged in',
        '+ Ready',
        'TAG2 OK [APPENDUID 1234567890 1] APPEND completed',
    ]);

    $mailbox = Mailbox::make();
    $mailbox->connect(new ImapConnection($stream));

    $folder = new Folder($mailbox, 'INBOX');
    $result = $folder->messages()->append('Hello world', $flag);

    expect($result->uidValidity())->toBe(1234567890);
    expect($result->uid())->toBe(1);
    $stream->assertNotWritten('SELECT');
    $stream->assertNotWritten('NOOP');
    $stream->assertWritten('TAG2 APPEND "INBOX" (\\Seen) {11}');
    $stream->assertWritten('Hello world');
})->with([ImapFlag::Seen, '\\Seen']);

test('flag adds flag to all matching messages', function () {
    $stream = new FakeStream;
    $stream->open();

    $stream->feed([
        '* OK [CAPABILITY IMAP4rev1] Welcome to IMAP',
        'TAG1 OK Logged in',
        'TAG2 OK SELECT completed',
        '* SEARCH 1 2 3',
        'TAG3 OK SEARCH completed',
        'TAG4 OK UID STORE completed',
    ]);

    $mailbox = Mailbox::make();
    $mailbox->connect(new ImapConnection($stream));

    $count = query($mailbox)->flag(ImapFlag::Seen, '+');

    expect($count)->toBe(3);
    $stream->assertWritten('TAG4 UID STORE 1:3 +FLAGS.SILENT (\Seen)');
});

test('flag removes flag from all matching messages', function () {
    $stream = new FakeStream;
    $stream->open();

    $stream->feed([
        '* OK [CAPABILITY IMAP4rev1] Welcome to IMAP',
        'TAG1 OK Logged in',
        'TAG2 OK SELECT completed',
        '* SEARCH 4 5',
        'TAG3 OK SEARCH completed',
        'TAG4 OK UID STORE completed',
    ]);

    $mailbox = Mailbox::make();
    $mailbox->connect(new ImapConnection($stream));

    $count = query($mailbox)->flag(ImapFlag::Flagged, '-');

    expect($count)->toBe(2);
    $stream->assertWritten('TAG4 UID STORE 4:5 -FLAGS.SILENT (\Flagged)');
});

test('flag returns zero when no messages match', function (bool $expunge) {
    $stream = new FakeStream;
    $stream->open();

    $stream->feed([
        '* OK [CAPABILITY IMAP4rev1] Welcome to IMAP',
        'TAG1 OK Logged in',
        'TAG2 OK SELECT completed',
        '* SEARCH',
        'TAG3 OK SEARCH completed',
    ]);

    $mailbox = Mailbox::make();
    $mailbox->connect(new ImapConnection($stream));

    $count = query($mailbox)->flag(ImapFlag::Seen, '+', $expunge);

    expect($count)->toBe(0);
    $stream->assertNotWritten('CAPABILITY');
    $stream->assertNotWritten('STORE');
    $stream->assertNotWritten('EXPUNGE');
})->with([false, true]);

test('markRead marks all matching messages as read', function () {
    $stream = new FakeStream;
    $stream->open();

    $stream->feed([
        '* OK [CAPABILITY IMAP4rev1] Welcome to IMAP',
        'TAG1 OK Logged in',
        'TAG2 OK SELECT completed',
        '* SEARCH 1 2 3',
        'TAG3 OK SEARCH completed',
        'TAG4 OK UID STORE completed',
    ]);

    $mailbox = Mailbox::make();
    $mailbox->connect(new ImapConnection($stream));

    $count = query($mailbox)->markRead();

    expect($count)->toBe(3);
    $stream->assertWritten('TAG4 UID STORE 1:3 +FLAGS.SILENT (\Seen)');
});

test('markUnread marks all matching messages as unread', function () {
    $stream = new FakeStream;
    $stream->open();

    $stream->feed([
        '* OK [CAPABILITY IMAP4rev1] Welcome to IMAP',
        'TAG1 OK Logged in',
        'TAG2 OK SELECT completed',
        '* SEARCH 1 2',
        'TAG3 OK SEARCH completed',
        'TAG4 OK UID STORE completed',
    ]);

    $mailbox = Mailbox::make();
    $mailbox->connect(new ImapConnection($stream));

    $count = query($mailbox)->markUnread();

    expect($count)->toBe(2);
    $stream->assertWritten('TAG4 UID STORE 1:2 -FLAGS.SILENT (\Seen)');
});

test('markFlagged flags all matching messages', function () {
    $stream = new FakeStream;
    $stream->open();

    $stream->feed([
        '* OK [CAPABILITY IMAP4rev1] Welcome to IMAP',
        'TAG1 OK Logged in',
        'TAG2 OK SELECT completed',
        '* SEARCH 5 6 7 8',
        'TAG3 OK SEARCH completed',
        'TAG4 OK UID STORE completed',
    ]);

    $mailbox = Mailbox::make();
    $mailbox->connect(new ImapConnection($stream));

    $count = query($mailbox)->markFlagged();

    expect($count)->toBe(4);
    $stream->assertWritten('TAG4 UID STORE 5:8 +FLAGS.SILENT (\Flagged)');
});

test('uid range to infinity searches with numeric upper bound', function () {
    $stream = new FakeStream;
    $stream->open();

    $stream->feed([
        '* OK [CAPABILITY IMAP4rev1] Welcome to IMAP',
        'TAG1 OK Logged in',
        'TAG2 OK SELECT completed',
        '* SEARCH',
        'TAG3 OK SEARCH completed',
    ]);

    $mailbox = Mailbox::make();
    $mailbox->connect(new ImapConnection($stream));

    $messages = query($mailbox)->uid(42, INF)->get();

    expect($messages)->toBeEmpty();
    $stream->assertWritten('TAG3 UID SEARCH UID 42:4294967295');
});

test('search and sort keep quoted header names separate from literal values', function () {
    $stream = new FakeStream;
    $stream->open();
    $stream->feed([
        '* OK [CAPABILITY IMAP4rev1] Welcome to IMAP',
        'TAG1 OK Logged in',
        'TAG2 OK SELECT completed',
        '* CAPABILITY IMAP4rev1 SORT',
        'TAG3 OK CAPABILITY completed',
        '+ Ready for header value',
        '* SEARCH',
        'TAG4 OK SEARCH completed',
        'TAG5 OK NOOP completed',
        '+ Ready for header value',
        '* SORT',
        'TAG6 OK SORT completed',
    ]);

    $mailbox = Mailbox::make();
    $mailbox->connect(new ImapConnection($stream));

    $query = query($mailbox)->seen()->orWhere(fn (ImapQueryBuilder $nested) => $nested->header('X-Tag(1)', 'café'));
    $query->count();
    $query->sortBy('date')->get();

    $stream->assertWritten("TAG4 UID SEARCH CHARSET UTF-8 OR (SEEN) (HEADER \"X-TAG(1)\" {5}\r\n");
    $stream->assertWritten("café)\r\n");
    $stream->assertWritten("TAG6 UID SORT (DATE) UTF-8 OR (SEEN) (HEADER \"X-TAG(1)\" {5}\r\n");
    $stream->assertWritten("café)\r\n");
});

test('search preserves literal values inside nested criteria', function (string $subject, string $charset) {
    $stream = new FakeStream;
    $stream->open();
    $stream->feed([
        '* OK [CAPABILITY IMAP4rev1] Welcome to IMAP',
        'TAG1 OK [CAPABILITY IMAP4rev1] Logged in',
        'TAG2 OK SELECT completed',
        '+ Ready for literal data',
        '+ Ready for literal data',
        '* SEARCH 1',
        'TAG3 OK SEARCH completed',
    ]);

    $mailbox = Mailbox::make();
    $mailbox->connect(new ImapConnection($stream));

    $query = query($mailbox)
        ->body("first\nsecond")
        ->orWhere('subject', $subject)
        ->header('Message-ID', '0');

    expect($query->toImap())->toBe("OR (BODY {12}\r\nfirst\nsecond) (SUBJECT {10}\r\n{$subject}) HEADER MESSAGE-ID \"0\"");
    expect($query->count())->toBe(1);

    $stream->assertWritten("TAG3 UID SEARCH {$charset}OR (BODY {12}\r\n");
    $stream->assertWritten("first\nsecond) (SUBJECT {10}\r\n");
    $stream->assertWritten("{$subject}) HEADER MESSAGE-ID \"0\"\r\n");
})->with([
    'ASCII' => ["third\rline", ''],
    'UTF-8' => ["café\rline", 'CHARSET UTF-8 '],
]);

test('unmarkFlagged unflags all matching messages', function () {
    $stream = new FakeStream;
    $stream->open();

    $stream->feed([
        '* OK [CAPABILITY IMAP4rev1] Welcome to IMAP',
        'TAG1 OK Logged in',
        'TAG2 OK SELECT completed',
        '* SEARCH 10',
        'TAG3 OK SEARCH completed',
        'TAG4 OK UID STORE completed',
    ]);

    $mailbox = Mailbox::make();
    $mailbox->connect(new ImapConnection($stream));

    $count = query($mailbox)->unmarkFlagged();

    expect($count)->toBe(1);
    $stream->assertWritten('TAG4 UID STORE 10 -FLAGS.SILENT (\Flagged)');
});

test('an unconstrained search defaults to all messages without modifying the query', function () {
    $stream = new FakeStream;
    $stream->open();
    $stream->feed([
        '* OK [CAPABILITY IMAP4rev1] Welcome to IMAP',
        'TAG1 OK [CAPABILITY IMAP4rev1] Logged in',
        'TAG2 OK SELECT completed',
        '* SEARCH 1 2',
        'TAG3 OK SEARCH completed',
    ]);

    $mailbox = Mailbox::make();
    $mailbox->connect(new ImapConnection($stream));

    $query = query($mailbox);

    expect($query->count())->toBe(2);
    expect($query->isEmpty())->toBeTrue();

    $stream->assertWritten("TAG3 UID SEARCH ALL\r\n");
});

test('delete rejects an empty condition group before searching', function () {
    $stream = new FakeStream;
    $stream->open();
    $stream->feed([
        '* OK [CAPABILITY IMAP4rev1] Welcome to IMAP',
        'TAG1 OK Logged in',
        'TAG2 OK SELECT completed',
    ]);

    $mailbox = Mailbox::make();
    $mailbox->connect(new ImapConnection($stream));

    $query = query($mailbox)->where(fn () => null);

    expect(fn () => $query->delete())->toThrow(InvalidArgumentException::class);

    $stream->assertNotWritten('UID SEARCH');
    $stream->assertNotWritten('UID STORE');
});

test('sort rejects a query containing only empty groups', function () {
    $stream = new FakeStream;
    $stream->open();
    $stream->feed([
        '* OK [CAPABILITY IMAP4rev1] Welcome to IMAP',
        'TAG1 OK Logged in',
        '* CAPABILITY IMAP4rev1 SORT',
        'TAG2 OK CAPABILITY completed',
        'TAG3 OK SELECT completed',
    ]);

    $mailbox = Mailbox::make();
    $mailbox->connect(new ImapConnection($stream));

    $query = query($mailbox)->orWhere(fn (ImapQueryBuilder $nested) => $nested->where(fn () => null));

    expect(fn () => $query->sortBy('date')->get())->toThrow(InvalidArgumentException::class);

    $stream->assertNotWritten('UID SORT');
});

test('delete marks all matching messages as deleted', function () {
    $stream = new FakeStream;
    $stream->open();

    $stream->feed([
        '* OK [CAPABILITY IMAP4rev1] Welcome to IMAP',
        'TAG1 OK Logged in',
        'TAG2 OK SELECT completed',
        '* SEARCH 1 2 3',
        'TAG3 OK SEARCH completed',
        'TAG4 OK UID STORE completed',
    ]);

    $mailbox = Mailbox::make();
    $mailbox->connect(new ImapConnection($stream));

    $count = query($mailbox)->delete();

    expect($count)->toBe(3);
    $stream->assertWritten('TAG4 UID STORE 1:3 +FLAGS.SILENT (\Deleted)');
});

test('delete with expunge only expunges matching messages', function () {
    $stream = new FakeStream;
    $stream->open();

    $stream->feed([
        '* OK [CAPABILITY IMAP4rev1] Welcome to IMAP',
        'TAG1 OK Logged in',
        'TAG2 OK SELECT completed',
        '* SEARCH 1 2',
        'TAG3 OK SEARCH completed',
        '* CAPABILITY IMAP4rev1 UIDPLUS',
        'TAG4 OK CAPABILITY completed',
        'TAG5 OK UID STORE completed',
        'TAG6 OK UID EXPUNGE completed',
    ]);

    $mailbox = Mailbox::make();
    $mailbox->connect(new ImapConnection($stream));

    $folder = new Folder($mailbox, 'INBOX');
    $query = new MessageQuery($folder, new ImapQueryBuilder);

    $count = $query->delete(expunge: true);

    expect($count)->toBe(2);
    $stream->assertWritten('TAG5 UID STORE 1:2 +FLAGS.SILENT (\Deleted)');
    $stream->assertWritten('TAG6 UID EXPUNGE 1:2');
});

test('bulk delete with expunge leaves matching messages untouched when UIDPLUS is unavailable', function () {
    $connection = ImapConnection::fake([
        '* OK [CAPABILITY IMAP4rev1] Welcome', 'TAG1 OK Logged in',
        'TAG2 OK SELECT completed',
        '* SEARCH 2 7', 'TAG3 OK SEARCH completed',
        '* CAPABILITY IMAP4rev1', 'TAG4 OK CAPABILITY completed',
    ]);
    $mailbox = new Mailbox;
    $mailbox->connect($connection);

    expect(fn () => query($mailbox)->delete(expunge: true))->toThrow(ImapCapabilityException::class, 'UIDPLUS');
    $connection->stream()->assertNotWritten('STORE');
    $connection->stream()->assertNotWritten('EXPUNGE');
    $connection->disconnect();
});

test('native move removes the originals without a separate expunge', function (string $capabilities) {
    $stream = new FakeStream;
    $stream->open();

    $stream->feed([
        '* OK [CAPABILITY IMAP4rev1] Welcome to IMAP',
        'TAG1 OK Logged in',
        'TAG2 OK SELECT completed',
        '* SEARCH 1 2 3',
        'TAG3 OK SEARCH completed',
        "* CAPABILITY $capabilities", 'TAG4 OK CAPABILITY completed',
        'TAG5 OK UID MOVE completed',
    ]);

    $mailbox = Mailbox::make();
    $mailbox->connect(new ImapConnection($stream));

    $count = query($mailbox)->move('Archive', expunge: true);

    expect($count)->toBe(3);
    $stream->assertWritten('TAG5 UID MOVE 1:3 "Archive"');
    $stream->assertNotWritten('UID STORE');
    $stream->assertNotWritten('EXPUNGE');
})->with(['IMAP4rev1 MOVE UIDPLUS', 'IMAP4rev2']);

test('move without MOVE support copies and deletes only the matching UIDs', function (bool $expunge) {
    $connection = ImapConnection::fake([
        '* OK [CAPABILITY IMAP4rev1] Welcome', 'TAG1 OK Logged in',
        'TAG2 OK SELECT completed',
        '* SEARCH 3 7', 'TAG3 OK SEARCH completed',
        '* CAPABILITY IMAP4rev1 UIDPLUS', 'TAG4 OK CAPABILITY completed',
        'TAG5 OK [COPYUID 777 3,7 42:43] COPY completed',
        'TAG6 OK STORE completed',
        ...($expunge ? ['TAG7 OK EXPUNGE completed'] : []),
    ]);
    $mailbox = Mailbox::make();
    $mailbox->connect($connection);

    expect(query($mailbox)->move('Équipe & RH', expunge: $expunge))->toBe(2);
    $connection->stream()->assertWritten('TAG5 UID COPY 3,7 "&AMk-quipe &- RH"');
    $connection->stream()->assertWritten('TAG6 UID STORE 3,7 +FLAGS.SILENT (\Deleted)');

    if ($expunge) {
        $connection->stream()->assertWritten('TAG7 UID EXPUNGE 3,7');
    } else {
        $connection->stream()->assertNotWritten('EXPUNGE');
    }

    $connection->disconnect();
})->with([false, true]);

test('move leaves the originals untouched when the fallback copy fails', function () {
    $connection = ImapConnection::fake([
        '* OK [CAPABILITY IMAP4rev1] Welcome', 'TAG1 OK Logged in',
        'TAG2 OK SELECT completed',
        '* SEARCH 3 7', 'TAG3 OK SEARCH completed',
        '* CAPABILITY IMAP4rev1 UIDPLUS', 'TAG4 OK CAPABILITY completed',
        'TAG5 NO COPY failed',
    ]);
    $mailbox = Mailbox::make();
    $mailbox->connect($connection);

    expect(fn () => query($mailbox)->move('Archive', expunge: true))->toThrow(ImapCommandException::class);
    $connection->stream()->assertNotWritten('UID STORE');
    $connection->stream()->assertNotWritten('EXPUNGE');
    $connection->disconnect();
});

test('move requires MOVE or UIDPLUS before changing any messages', function () {
    $connection = ImapConnection::fake([
        '* OK [CAPABILITY IMAP4rev1] Welcome', 'TAG1 OK Logged in',
        'TAG2 OK SELECT completed',
        '* SEARCH 3 7', 'TAG3 OK SEARCH completed',
        '* CAPABILITY IMAP4rev1 IMAP4rev2 ENABLE', 'TAG4 OK CAPABILITY completed',
    ]);
    $mailbox = Mailbox::make();
    $mailbox->connect($connection);

    expect(fn () => query($mailbox)->move('Archive'))->toThrow(ImapCapabilityException::class);
    $connection->stream()->assertNotWritten('UID MOVE');
    $connection->stream()->assertNotWritten('UID COPY');
    $connection->stream()->assertNotWritten('UID STORE');
    $connection->disconnect();
});

test('move returns zero when no messages match', function () {
    $stream = new FakeStream;
    $stream->open();

    $stream->feed([
        '* OK [CAPABILITY IMAP4rev1] Welcome to IMAP',
        'TAG1 OK Logged in',
        'TAG2 OK SELECT completed',
        '* SEARCH',
        'TAG3 OK SEARCH completed',
    ]);

    $mailbox = Mailbox::make();
    $mailbox->connect(new ImapConnection($stream));

    $count = query($mailbox)->move('Archive');

    expect($count)->toBe(0);
});

test('copy copies all matching messages to folder', function () {
    $stream = new FakeStream;
    $stream->open();

    $stream->feed([
        '* OK [CAPABILITY IMAP4rev1] Welcome to IMAP',
        'TAG1 OK Logged in',
        'TAG2 OK SELECT completed',
        '* SEARCH 4 5',
        'TAG3 OK SEARCH completed',
        'TAG4 OK UID COPY completed',
    ]);

    $mailbox = Mailbox::make();
    $mailbox->connect(new ImapConnection($stream));

    $count = query($mailbox)->copy('Backup');

    expect($count)->toBe(2);
    $stream->assertWritten('TAG4 UID COPY 4:5 "Backup"');
});

test('copy returns zero when no messages match', function () {
    $stream = new FakeStream;
    $stream->open();

    $stream->feed([
        '* OK [CAPABILITY IMAP4rev1] Welcome to IMAP',
        'TAG1 OK Logged in',
        'TAG2 OK SELECT completed',
        '* SEARCH',
        'TAG3 OK SEARCH completed',
    ]);

    $mailbox = Mailbox::make();
    $mailbox->connect(new ImapConnection($stream));

    $count = query($mailbox)->copy('Backup');

    expect($count)->toBe(0);
});

test('cloned queries can change filters and sorting independently on the same connection', function () {
    $connection = ImapConnection::fake([
        '* OK [CAPABILITY IMAP4rev1] Welcome', 'TAG1 OK Logged in',
        '* CAPABILITY IMAP4rev1 SORT', 'TAG2 OK CAPABILITY completed',
        'TAG3 OK SELECT completed',
        '* SORT 1 2', 'TAG4 OK SORT completed',
        'TAG5 OK NOOP completed',
        '* SORT 2', 'TAG6 OK SORT completed',
    ]);
    $mailbox = Mailbox::make();
    $mailbox->connect($connection);

    $base = query($mailbox)->sortBy('date');
    $unseen = (clone $base)->sortBy('size')->unseen();

    expect($base->uids()->all())->toBe([1, 2]);
    expect($base->isEmpty())->toBeTrue();
    expect($unseen->uids()->all())->toBe([2]);

    $connection->stream()->assertWritten('TAG4 UID SORT (DATE) UTF-8 ALL');
    $connection->stream()->assertWritten('TAG6 UID SORT (DATE SIZE) UTF-8 UNSEEN');
    $connection->disconnect();
});

test('sortBy fails with incorrect string key', function () {
    query()->sortBy('invalid');
})->throws(ValueError::class);

test('sortBy fails with incorrect string direction', function () {
    query()->sortBy('date', 'invalid');
})->throws(ValueError::class);

test('sortBy sends correct sort command with ascending order', function () {
    $stream = new FakeStream;
    $stream->open();

    $stream->feed([
        '* OK [CAPABILITY IMAP4rev1] Welcome to IMAP',
        'TAG1 OK Logged in',
        '* CAPABILITY IMAP4rev1 SORT',
        'TAG2 OK CAPABILITY completed',
        'TAG3 OK SELECT completed',
        '* SORT 3 1 2',
        'TAG4 OK SORT completed',
        '* 1 FETCH (UID 1 FLAGS ())',
        '* 2 FETCH (UID 2 FLAGS ())',
        '* 3 FETCH (UID 3 FLAGS ())',
        'TAG5 OK UID FETCH completed',
    ]);

    $mailbox = Mailbox::make();
    $mailbox->connect(new ImapConnection($stream));

    $uids = query($mailbox)
        ->orderByUid(ImapSortDirection::Descending)
        ->sortBy('date')
        ->with(MessageData::flags())
        ->get()
        ->map(fn (MessageInterface $message) => $message->uid())
        ->all();

    $stream->assertWritten('TAG4 UID SORT (DATE) UTF-8 ALL');

    expect($uids)->toBe([3, 1, 2]);
});

test('sortBy recognizes extended SORT capabilities', function () {
    $stream = new FakeStream;
    $stream->open();

    $stream->feed([
        '* OK [CAPABILITY IMAP4rev1] Welcome to IMAP',
        'TAG1 OK Logged in',
        '* CAPABILITY IMAP4rev1 SORT=DISPLAY',
        'TAG2 OK CAPABILITY completed',
        'TAG3 OK SELECT completed',
        '* SORT 1',
        'TAG4 OK SORT completed',
    ]);

    $mailbox = Mailbox::make();
    $mailbox->connect(new ImapConnection($stream));

    query($mailbox)->sortBy('date')->get();

    $stream->assertWritten('TAG4 UID SORT (DATE) UTF-8 ALL');
});

test('sort sends literal search values using its existing charset', function () {
    $stream = new FakeStream;
    $stream->open();
    $stream->feed([
        '* OK [CAPABILITY IMAP4rev1] Welcome to IMAP',
        'TAG1 OK Logged in',
        '* CAPABILITY IMAP4rev1 SORT',
        'TAG2 OK CAPABILITY completed',
        'TAG3 OK SELECT completed',
        '+ Ready for literal data',
        '* SORT',
        'TAG4 OK SORT completed',
    ]);

    $mailbox = Mailbox::make();
    $mailbox->connect(new ImapConnection($stream));

    expect(query($mailbox)->text('café')->sortBy('date')->get())->toBeEmpty();

    $stream->assertWritten("TAG4 UID SORT (DATE) UTF-8 TEXT {5}\r\n");
    $stream->assertWritten("café\r\n");
});

test('sortBy sends correct sort command with descending order', function () {
    $stream = new FakeStream;
    $stream->open();

    $stream->feed([
        '* OK [CAPABILITY IMAP4rev1] Welcome to IMAP',
        'TAG1 OK Logged in',
        '* CAPABILITY IMAP4rev1 SORT',
        'TAG2 OK CAPABILITY completed',
        'TAG3 OK SELECT completed',
        '* SORT 2 1 3',
        'TAG4 OK SORT completed',
    ]);

    $mailbox = Mailbox::make();
    $mailbox->connect(new ImapConnection($stream));

    query($mailbox)->sortBy('date', ImapSortDirection::Descending)->get();

    $stream->assertWritten('TAG4 UID SORT (REVERSE DATE) UTF-8 ALL');
});

test('sortBy sends multiple sort criteria in priority order', function () {
    $stream = new FakeStream;
    $stream->open();

    $stream->feed([
        '* OK [CAPABILITY IMAP4rev1] Welcome to IMAP',
        'TAG1 OK Logged in',
        '* CAPABILITY IMAP4rev1 SORT',
        'TAG2 OK CAPABILITY completed',
        'TAG3 OK SELECT completed',
        '* SORT 2 1 3',
        'TAG4 OK SORT completed',
    ]);

    $mailbox = Mailbox::make();
    $mailbox->connect(new ImapConnection($stream));

    query($mailbox)
        ->sortBy('subject')
        ->sortBy('date', ImapSortDirection::Descending)
        ->get();

    $stream->assertWritten('TAG4 UID SORT (SUBJECT REVERSE DATE) UTF-8 ALL');
});

test('orderByUid replaces server sorting', function () {
    $stream = new FakeStream;
    $stream->open();

    $stream->feed([
        '* OK [CAPABILITY IMAP4rev1] Welcome to IMAP',
        'TAG1 OK Logged in',
        'TAG2 OK SELECT completed',
        '* SEARCH 3 1 2',
        'TAG3 OK UID SEARCH completed',
    ]);

    $mailbox = Mailbox::make();
    $mailbox->connect(new ImapConnection($stream));

    $uids = query($mailbox)
        ->sortBy('date')
        ->orderByUid()
        ->get()
        ->map(fn (MessageInterface $message) => $message->uid())
        ->all();

    expect($uids)->toBe([1, 2, 3]);
});

test('sortBy works with ImapSortKey enum', function () {
    $stream = new FakeStream;
    $stream->open();

    $stream->feed([
        '* OK [CAPABILITY IMAP4rev1] Welcome to IMAP',
        'TAG1 OK Logged in',
        '* CAPABILITY IMAP4rev1 SORT',
        'TAG2 OK CAPABILITY completed',
        'TAG3 OK SELECT completed',
        '* SORT 1 2 3',
        'TAG4 OK SORT completed',
    ]);

    $mailbox = Mailbox::make();
    $mailbox->connect(new ImapConnection($stream));

    query($mailbox)->sortBy(ImapSortKey::Subject)->get();

    $stream->assertWritten('TAG4 UID SORT (SUBJECT) UTF-8 ALL');
});

test('sortBy combined with search criteria', function () {
    $stream = new FakeStream;
    $stream->open();

    $stream->feed([
        '* OK [CAPABILITY IMAP4rev1] Welcome to IMAP',
        'TAG1 OK Logged in',
        '* CAPABILITY IMAP4rev1 SORT',
        'TAG2 OK CAPABILITY completed',
        'TAG3 OK SELECT completed',
        '* SORT 5 3',
        'TAG4 OK SORT completed',
    ]);

    $mailbox = Mailbox::make();
    $mailbox->connect(new ImapConnection($stream));

    query($mailbox)->unseen()->sortBy('arrival', ImapSortDirection::Descending)->get();

    $stream->assertWritten('TAG4 UID SORT (REVERSE ARRIVAL) UTF-8 UNSEEN');
});

test('sortBy throws exception when SORT capability is not available', function () {
    $stream = new FakeStream;
    $stream->open();

    $stream->feed([
        '* OK [CAPABILITY IMAP4rev1] Welcome to IMAP',
        'TAG1 OK Logged in',
        '* CAPABILITY IMAP4rev1',
        'TAG2 OK CAPABILITY completed',
    ]);

    $mailbox = Mailbox::make();
    $mailbox->connect(new ImapConnection($stream));

    query($mailbox)->sortBy('date', 'desc')->get();
})->throws(ImapCapabilityException::class);

test('chunk orders all identifiers before paging and restores pagination', function (string $order, int $startChunk, array $expected) {
    $stream = new FakeStream;
    $stream->open();
    $stream->feed([
        '* OK [CAPABILITY IMAP4rev1] Welcome to IMAP',
        'TAG1 OK Logged in',
        'TAG2 OK SELECT completed',
        '* SEARCH 50 2 100 1 10',
        'TAG3 OK SEARCH completed',
    ]);

    $mailbox = Mailbox::make();
    $mailbox->connect(new ImapConnection($stream));

    $query = new MessageQuery(new Folder($mailbox, 'test'), new ImapQueryBuilder);
    $query->orderByUid($order)->limit(7, 3);
    $chunks = [];

    $query->chunk(function (MessageCollection $messages, int $page) use (&$chunks) {
        $chunks[$page] = $messages->map->uid()->all();

        expect($messages->total())->toBe(5);
    }, 2, $startChunk);

    expect($chunks)->toBe($expected);
    expect($query->getLimit())->toBe(7);
    expect($query->getPage())->toBe(3);
})->with([
    ['asc', 1, [1 => [1, 2], 2 => [10, 50], 3 => [100]]],
    ['desc', 1, [1 => [100, 50], 2 => [10, 2], 3 => [1]]],
    ['asc', 2, [2 => [10, 50], 3 => [100]]],
    ['desc', 2, [2 => [10, 2], 3 => [1]]],
]);

test('a failed chunk callback preserves the query page and limit', function () {
    $stream = new FakeStream;
    $stream->open();
    $stream->feed([
        '* OK [CAPABILITY IMAP4rev1] Welcome to IMAP',
        'TAG1 OK Logged in',
        'TAG2 OK SELECT completed',
        '* SEARCH 1 2 3',
        'TAG3 OK SEARCH completed',
    ]);

    $mailbox = Mailbox::make();
    $mailbox->connect(new ImapConnection($stream));
    $query = new MessageQuery(new Folder($mailbox, 'test'), new ImapQueryBuilder);
    $query->limit(7, 3);

    expect(fn () => $query->chunk(fn () => throw new LogicException('Chunk failed'), 2))
        ->toThrow(LogicException::class, 'Chunk failed');

    expect($query->getLimit())->toBe(7)
        ->and($query->getPage())->toBe(3);
});

test('chunk sorts the search results only once', function (string $order) {
    $identifiers = new class(['50', '2', '100', '1', '10']) extends Collection
    {
        public int $sorts = 0;

        public function sort($callback = null)
        {
            $this->sorts++;

            return parent::sort($callback);
        }

        public function sortDesc($options = SORT_REGULAR)
        {
            $this->sorts++;

            return parent::sortDesc($options);
        }
    };

    $query = new class(new Folder(new Mailbox, 'test'), new ImapQueryBuilder) extends MessageQuery
    {
        public Collection $identifiers;

        protected function matchingUids(): Collection
        {
            return $this->identifiers;
        }
    };

    $query->identifiers = $identifiers;
    $query->orderByUid($order);
    $processed = 0;

    $query->chunk(function (MessageCollection $messages) use (&$processed) {
        $processed += $messages->count();
    }, 2);

    expect($processed)->toBe(5);
    expect($identifiers->sorts)->toBe(1);
})->with(['asc', 'desc']);

test('get still sorts identifiers before pagination', function (string $order, array $expected) {
    $stream = new FakeStream;
    $stream->open();
    $stream->feed([
        '* OK [CAPABILITY IMAP4rev1] Welcome to IMAP',
        'TAG1 OK Logged in',
        'TAG2 OK SELECT completed',
        '* SEARCH 50 2 100 1 10',
        'TAG3 OK SEARCH completed',
    ]);

    $mailbox = Mailbox::make();
    $mailbox->connect(new ImapConnection($stream));
    $query = new MessageQuery(new Folder($mailbox, 'test'), new ImapQueryBuilder);

    $messages = $query->orderByUid($order)->limit(2, 2)->get();

    expect($messages->map->uid()->all())->toBe($expected);
    expect($messages->total())->toBe(5);
})->with([
    ['asc', [10, 50]],
    ['desc', [10, 2]],
]);

test('uids returns the requested page in UID order without fetching messages', function () {
    $stream = new FakeStream;
    $stream->open();
    $stream->feed([
        '* OK [CAPABILITY IMAP4rev1] Welcome to IMAP',
        'TAG1 OK Logged in',
        'TAG2 OK SELECT completed',
        '* SEARCH 50 2 100 1 10',
        'TAG3 OK SEARCH completed',
    ]);

    $mailbox = Mailbox::make();
    $mailbox->connect(new ImapConnection($stream));

    $query = (new Folder($mailbox, 'INBOX'))->messages()->unseen()->with(MessageData::text())->orderByUid()->limit(2, 2);

    expect($query->uids()->all())->toBe([10, 50]);
    $stream->assertWritten('TAG3 UID SEARCH UNSEEN');
    $stream->assertNotWritten('UID FETCH');
});

test('uids preserves server sort order', function () {
    $stream = new FakeStream;
    $stream->open();
    $stream->feed([
        '* OK [CAPABILITY IMAP4rev1] Welcome to IMAP',
        'TAG1 OK Logged in',
        '* CAPABILITY IMAP4rev1 SORT',
        'TAG2 OK CAPABILITY completed',
        'TAG3 OK SELECT completed',
        '* SORT 50 2 100 1 10',
        'TAG4 OK SORT completed',
    ]);

    $mailbox = Mailbox::make();
    $mailbox->connect(new ImapConnection($stream));

    $query = (new Folder($mailbox, 'INBOX'))->messages()->sortBy('date')->limit(2, 2);

    expect($query->uids()->all())->toBe([100, 1]);
    $stream->assertWritten('TAG4 UID SORT (DATE) UTF-8 ALL');
    $stream->assertNotWritten('UID FETCH');
});

test('get preserves server sort order before pagination', function () {
    $stream = new FakeStream;
    $stream->open();
    $stream->feed([
        '* OK [CAPABILITY IMAP4rev1] Welcome to IMAP',
        'TAG1 OK Logged in',
        '* CAPABILITY IMAP4rev1 SORT',
        'TAG2 OK CAPABILITY completed',
        'TAG3 OK SELECT completed',
        '* SORT 50 2 100 1 10',
        'TAG4 OK SORT completed',
        '* 1 FETCH (UID 1 FLAGS ())',
        '* 2 FETCH (UID 100 FLAGS ())',
        'TAG5 OK FETCH completed',
    ]);

    $mailbox = Mailbox::make();
    $mailbox->connect(new ImapConnection($stream));
    $query = new MessageQuery(new Folder($mailbox, 'test'), new ImapQueryBuilder);

    $messages = $query->sortBy('date')->with(MessageData::flags())->limit(2, 2)->get();

    expect($messages->map->uid()->all())->toBe([100, 1]);
    expect($messages->total())->toBe(5);
});

test('chunk fetches metadata for each sorted page even when the callback switches folders', function () {
    $stream = new FakeStream;
    $stream->open();
    $stream->feed([
        '* OK [CAPABILITY IMAP4rev1] Welcome to IMAP',
        'TAG1 OK Logged in',
        'TAG2 OK SELECT completed',
        '* SEARCH 50 2 100',
        'TAG3 OK SEARCH completed',
        '* 1 FETCH (UID 2 RFC822.SIZE 20)',
        '* 2 FETCH (UID 50 RFC822.SIZE 500)',
        'TAG4 OK FETCH completed',
        'TAG5 OK SELECT completed',
        'TAG6 OK SELECT completed',
        '* 3 FETCH (UID 100 RFC822.SIZE 1000)',
        'TAG7 OK FETCH completed',
    ]);

    $mailbox = Mailbox::make();
    $mailbox->connect(new ImapConnection($stream));
    $query = (new Folder($mailbox, 'INBOX'))->messages();
    $archive = new Folder($mailbox, 'Archive');
    $chunks = [];

    $query->orderByUid()->with(MessageData::size())->chunk(function (MessageCollection $messages, int $page) use (&$chunks, $archive) {
        $chunks[] = $messages->mapWithKeys(fn (MessageInterface $message) => [$message->uid() => $message->size()])->all();

        if ($page === 1) {
            $archive->select();
        }
    }, 2);

    expect($chunks)->toBe([[2 => 20, 50 => 500], [100 => 1000]]);
    $stream->assertWritten('TAG4 UID FETCH 2,50 (RFC822.SIZE)');
    $stream->assertWritten('TAG5 SELECT "Archive"');
    $stream->assertWritten('TAG6 SELECT "INBOX"');
    $stream->assertWritten('TAG7 UID FETCH 100 (RFC822.SIZE)');
});

test('lazy defers fetching and stops when iteration stops', function () {
    $stream = new FakeStream;
    $stream->open();
    $stream->feed([
        '* OK [CAPABILITY IMAP4rev1] Welcome to IMAP',
        'TAG1 OK Logged in',
        'TAG2 OK SELECT completed',
        'TAG3 OK SELECT completed',
        '* SEARCH 3 1 2',
        'TAG4 OK SEARCH completed',
        '* 1 FETCH (UID 1 RFC822.SIZE 10)',
        '* 2 FETCH (UID 2 RFC822.SIZE 20)',
        'TAG5 OK FETCH completed',
    ]);

    $mailbox = Mailbox::make();
    $mailbox->connect(new ImapConnection($stream));

    $inbox = new Folder($mailbox, 'INBOX');
    $archive = new Folder($mailbox, 'Archive');
    $messages = $inbox->messages()->orderByUid()->with(MessageData::size())->lazy(2);

    $archive->select();
    $stream->assertNotWritten('UID SEARCH');
    $stream->assertNotWritten('UID FETCH');

    expect($messages->first()->uid())->toBe(1);
    $stream->assertWritten('TAG3 SELECT "INBOX"');
    $stream->assertWritten('TAG4 UID SEARCH ALL');
    $stream->assertWritten('TAG5 UID FETCH 1:2 (RFC822.SIZE)');
    $stream->assertNotWritten('UID FETCH');
});

test('lazy preserves server sort order across batches when messages disappear', function () {
    $stream = new FakeStream;
    $stream->open();
    $stream->feed([
        '* OK [CAPABILITY IMAP4rev1] Welcome to IMAP',
        'TAG1 OK Logged in',
        '* CAPABILITY IMAP4rev1 SORT',
        'TAG2 OK CAPABILITY completed',
        'TAG3 OK SELECT completed',
        '* SORT 50 2 100',
        'TAG4 OK SORT completed',
        '* 1 FETCH (UID 50 RFC822.SIZE 500)',
        'TAG5 OK FETCH completed',
        'TAG6 OK SELECT completed',
        'TAG7 OK SELECT completed',
        'TAG8 OK FETCH completed',
        '* 2 FETCH (UID 100 RFC822.SIZE 1000)',
        'TAG9 OK FETCH completed',
    ]);

    $mailbox = Mailbox::make();
    $mailbox->connect(new ImapConnection($stream));

    $inbox = new Folder($mailbox, 'INBOX');
    $archive = new Folder($mailbox, 'Archive');
    $uids = $inbox->messages()->sortBy('date')->with(MessageData::size())->lazy(1)
        ->map(function (MessageInterface $message) use ($archive) {
            if ($message->uid() === 50) {
                $archive->select();
            }

            return $message->uid();
        });

    expect($uids->all())->toBe([50, 100]);
    $stream->assertWritten('TAG4 UID SORT (DATE) UTF-8 ALL');
    $stream->assertWritten('TAG7 SELECT "INBOX"');
    $stream->assertWritten('TAG8 UID FETCH 2 (RFC822.SIZE)');
    $stream->assertWritten('TAG9 UID FETCH 100 (RFC822.SIZE)');
});

test('chunk skips an empty batch and preserves the original page numbers and total', function () {
    $connection = ImapConnection::fake([
        '* OK [CAPABILITY IMAP4rev1] Welcome', 'TAG1 OK Logged in',
        'TAG2 OK SELECT completed',
        '* SEARCH 1 2 3 4', 'TAG3 OK SEARCH completed',
        '* 1 FETCH (UID 1 FLAGS ())', 'TAG4 OK FETCH completed',
        'TAG5 OK FETCH completed',
        '* 2 FETCH (UID 3 FLAGS ())', 'TAG6 OK FETCH completed',
    ]);
    $mailbox = Mailbox::make();
    $mailbox->connect($connection);
    $chunks = [];

    $query = query($mailbox)->orderByUid()->with(MessageData::flags());
    $query->chunk(function (MessageCollection $messages, int $page) use (&$chunks) {
        $chunks[$page] = $messages->map->uid()->all();

        expect($messages->total())->toBe(4);

        if ($page === 3) {
            return false;
        }
    }, chunkSize: 1);

    expect($chunks)->toBe([1 => [1], 3 => [3]]);
    $connection->stream()->assertNotWritten('UID FETCH 4 ');
    $connection->disconnect();
});

test('chunk skips unavailable pages without changing pagination', function (string $search, int $startChunk) {
    $stream = new FakeStream;
    $stream->open();
    $stream->feed([
        '* OK [CAPABILITY IMAP4rev1] Welcome to IMAP',
        'TAG1 OK Logged in',
        'TAG2 OK SELECT completed',
        $search,
        'TAG3 OK SEARCH completed',
    ]);

    $mailbox = Mailbox::make();
    $mailbox->connect(new ImapConnection($stream));
    $query = new MessageQuery(new Folder($mailbox, 'test'), new ImapQueryBuilder);
    $query->limit(7, 3);
    $calls = 0;

    $query->chunk(function () use (&$calls) {
        $calls++;
    }, 2, $startChunk);

    expect($calls)->toBe(0);
    expect($query->getLimit())->toBe(7);
    expect($query->getPage())->toBe(3);
})->with([
    ['* SEARCH', 1],
    ['* SEARCH 1 2 3', 3],
]);

test('query can be reused with a different order after stopping chunking', function () {
    $stream = new FakeStream;
    $stream->open();
    $stream->feed([
        '* OK [CAPABILITY IMAP4rev1] Welcome to IMAP',
        'TAG1 OK Logged in',
        'TAG2 OK SELECT completed',
        '* SEARCH 50 2 100 1 10',
        'TAG3 OK SEARCH completed',
        'TAG4 OK NOOP completed',
        '* SEARCH 50 2 100 1 10',
        'TAG5 OK SEARCH completed',
    ]);

    $mailbox = Mailbox::make();
    $mailbox->connect(new ImapConnection($stream));
    $query = new MessageQuery(new Folder($mailbox, 'test'), new ImapQueryBuilder);
    $query->orderByUid()->limit(2, 2);
    $chunks = [];

    $query->chunk(function (MessageCollection $messages, int $page) use (&$chunks) {
        $chunks[$page] = $messages->map->uid()->all();

        return false;
    }, 3);

    expect($chunks)->toBe([1 => [1, 2, 10]]);
    expect($query->getLimit())->toBe(2);
    expect($query->getPage())->toBe(2);
    expect($query->orderByUid('desc')->get()->map->uid()->all())->toBe([10, 2]);
});

test('fetch reads fields in any response order', function (array $order) {
    $head = "Subject: Example\r\nContent-Type: text/plain\r\n\r\n";
    $body = str_repeat("UID FLAGS BODYSTRUCTURE [HEADER] [TEXT]\r\n", 1024);
    $fields = [
        'uid' => 'UID 42',
        'flags' => 'FLAGS (\\Seen custom)',
        'size' => 'RFC822.SIZE 123456',
        'head' => 'BODY[HEADER] {'.strlen($head)."}\r\n".$head,
        'body' => 'BODY[TEXT] {'.strlen($body)."}\r\n".$body,
        'structure' => 'BODYSTRUCTURE ("text" "plain" ("charset" "utf-8") NIL NIL "7bit" 100 5)',
    ];

    $stream = new FakeStream;
    $stream->open();
    $stream->feed([
        '* OK [CAPABILITY IMAP4rev1] Welcome to IMAP',
        'TAG1 OK Logged in',
        'TAG2 OK SELECT completed',
        '* SEARCH 42',
        'TAG3 OK SEARCH completed',
    ]);
    $stream->feedRaw('* 1 FETCH ('.implode(' ', array_map(fn (string $key) => $fields[$key], $order)).")\r\n");
    $stream->feed('TAG4 OK FETCH completed');

    $mailbox = Mailbox::make();
    $mailbox->connect(new ImapConnection($stream));
    $query = new MessageQuery(new Folder($mailbox, 'test'), new ImapQueryBuilder);

    $message = $query->with(
        MessageData::flags(),
        MessageData::size(),
        MessageData::headers(),
        MessageData::text(),
        MessageData::bodyStructure(),
    )->get()->sole();

    expect($message->uid())->toBe(42);
    expect($message->flags())->toBe(['\\Seen', 'custom']);
    expect($message->size())->toBe(123456);
    expect($message->head())->toBe($head);
    expect($message->body())->toBe($body);
    expect($message->bodyStructure())->toHaveCount(1);
})->with([
    [['uid', 'flags', 'size', 'head', 'body', 'structure']],
    [['structure', 'body', 'head', 'size', 'flags', 'uid']],
    [['body', 'flags', 'structure', 'uid', 'head', 'size']],
]);

test('fetch distinguishes missing fields from a zero size', function (string $fields, ?int $size) {
    $stream = new FakeStream;
    $stream->open();
    $stream->feed([
        '* PREAUTH Ready',
        'TAG1 OK SELECT completed',
        '* 1 FETCH ('.$fields.')',
        'TAG2 OK FETCH completed',
    ]);

    $mailbox = Mailbox::make();
    $mailbox->connect(new ImapConnection($stream));
    $mailbox->inbox()->select();
    $message = collect($mailbox->connection()->fetch(42, 'UID')->messages())->sole();

    expect($message->uid())->toBe(42);
    expect($message->flags())->toBe([]);
    expect($message->size())->toBe($size);
    expect($message->head())->toBe('');
    expect($message->body())->toBe('');
    expect($message->bodyStructure())->toBeNull();
})->with([
    ['UID 42', null],
    ['UID 42 FLAGS () RFC822.SIZE 0 BODY[HEADER] "" BODY[TEXT] ""', 0],
]);

test('fetch keeps the first occurrence of duplicate fields', function () {
    $stream = new FakeStream;
    $stream->open();
    $stream->feed([
        '* OK [CAPABILITY IMAP4rev1] Welcome to IMAP',
        'TAG1 OK Logged in',
        'TAG2 OK SELECT completed',
        '* SEARCH 42',
        'TAG3 OK SEARCH completed',
        '* 1 FETCH (UID 42 RFC822.SIZE 100 FLAGS (\\Seen) BODY[HEADER] "first header" BODY[TEXT] "first body" UID 99 RFC822.SIZE 200 FLAGS (\\Flagged) BODY[HEADER] "second header" BODY[TEXT] "second body")',
        'TAG4 OK FETCH completed',
    ]);

    $mailbox = Mailbox::make();
    $mailbox->connect(new ImapConnection($stream));
    $query = new MessageQuery(new Folder($mailbox, 'test'), new ImapQueryBuilder);

    $message = $query->with(
        MessageData::flags(),
        MessageData::size(),
        MessageData::headers(),
        MessageData::text(),
    )->get()->sole();

    expect($message->uid())->toBe(42);
    expect($message->size())->toBe(100);
    expect($message->flags())->toBe(['\\Seen']);
    expect($message->head())->toBe('first header');
    expect($message->body())->toBe('first body');
});

test('fetch does not confuse nested or quoted values with field names', function () {
    $stream = new FakeStream;
    $stream->open();
    $stream->feed([
        '* OK [CAPABILITY IMAP4rev1] Welcome to IMAP',
        'TAG1 OK Logged in',
        'TAG2 OK SELECT completed',
        '* SEARCH 42',
        'TAG3 OK SEARCH completed',
        '* 1 FETCH (X-EXTRA (UID 99 RFC822.SIZE 999) X-LABEL "UID" X-HEADER "[HEADER]" BODY[1] "other body part" UID 42 RFC822.SIZE 100 BODY[HEADER] "header" BODY[TEXT] "body")',
        'TAG4 OK FETCH completed',
    ]);

    $mailbox = Mailbox::make();
    $mailbox->connect(new ImapConnection($stream));
    $query = new MessageQuery(new Folder($mailbox, 'test'), new ImapQueryBuilder);

    $message = $query->with(
        MessageData::size(),
        MessageData::headers(),
        MessageData::text(),
    )->get()->sole();

    expect($message->uid())->toBe(42);
    expect($message->size())->toBe(100);
    expect($message->head())->toBe('header');
    expect($message->body())->toBe('body');
});

test('fetch merges unsolicited updates into the fetched message', function (array $responses, array $flags): void {
    $connection = ImapConnection::fake([
        '* PREAUTH [CAPABILITY IMAP4rev1] Ready',
        'TAG1 OK SELECT completed',
        '* SEARCH 42',
        'TAG2 OK SEARCH completed',
        ...$responses,
        'TAG3 OK FETCH completed',
    ]);

    $mailbox = Mailbox::make();
    $mailbox->connect($connection);

    $message = query($mailbox)->with(
        MessageData::size(),
        MessageData::flags(),
        MessageData::headers(),
        MessageData::text(),
    )->get()->sole();

    expect($message->uid())->toBe(42);
    expect($message->size())->toBe(100);
    expect($message->head())->toBe('Subject: Hello');
    expect($message->body())->toBe('message body');
    expect($message->flags())->toBe($flags);
})->with([
    'after the message' => [[
        '* 1 FETCH (UID 42 RFC822.SIZE 100 FLAGS () BODY[HEADER] "Subject: Hello" BODY[TEXT] "message body")',
        '* 1 FETCH (UID 42 FLAGS (\\Seen))',
    ], ['\\Seen']],
    'before the message' => [[
        '* 1 FETCH (UID 42 FLAGS (\\Seen))',
        '* 1 FETCH (UID 42 RFC822.SIZE 100 FLAGS (\\Seen \\Flagged) BODY[HEADER] "Subject: Hello" BODY[TEXT] "message body")',
    ], ['\\Seen', '\\Flagged']],
    'without flags' => [[
        '* 1 FETCH (UID 42 RFC822.SIZE 100 FLAGS (\\Seen) BODY[HEADER] "Subject: Hello" BODY[TEXT] "message body")',
        '* 1 FETCH (UID 42 MODSEQ (7))',
    ], ['\\Seen']],
]);
