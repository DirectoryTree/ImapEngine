<?php

use DirectoryTree\ImapEngine\Connection\ImapConnection;
use DirectoryTree\ImapEngine\Connection\Streams\FakeStream;
use DirectoryTree\ImapEngine\Exceptions\ImapCapabilityException;
use DirectoryTree\ImapEngine\Fetch\ChangedSince;
use DirectoryTree\ImapEngine\Folder;
use DirectoryTree\ImapEngine\Idle\Events\FolderSelected;
use DirectoryTree\ImapEngine\Mailbox;
use DirectoryTree\ImapEngine\Selection\CondStore;
use DirectoryTree\ImapEngine\Selection\QuickResync;
use DirectoryTree\ImapEngine\Store\UnchangedSince;

test('select returns typed condstore metadata', function () {
    $stream = new FakeStream;
    $stream->open();
    $stream->feed([
        '* OK Welcome to IMAP',
        '* 3 EXISTS',
        '* 0 RECENT',
        '* OK [UIDVALIDITY 777] UIDs valid',
        '* OK [UIDNEXT 10] Predicted next UID',
        '* OK [HIGHESTMODSEQ 42] Highest',
        '* OK [PERMANENTFLAGS (\\Seen \\*)] Flags permitted',
        'TAG1 OK SELECT completed',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');

    $result = $connection->select('INBOX', new CondStore);

    $stream->assertWritten('TAG1 SELECT "INBOX" (CONDSTORE)');
    expect($result->exists())->toBe(3);
    expect($result->recent())->toBe(0);
    expect($result->uidValidity())->toBe(777);
    expect($result->uidNext())->toBe(10);
    expect($result->highestModSequence())->toBe(42);
    expect($result->permanentFlags())->toBe(['\\Seen', '\\*']);
    expect($result->supportsModSequences())->toBeTrue();
});

test('select reports when mod sequences are unavailable', function () {
    $stream = new FakeStream;
    $stream->open();
    $stream->feed([
        '* OK Welcome to IMAP',
        '* OK [NOMODSEQ] No persistent mod sequences',
        'TAG1 OK SELECT completed',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');

    $result = $connection->select('INBOX', new CondStore);

    expect($result->highestModSequence())->toBeNull();
    expect($result->supportsModSequences())->toBeFalse();
});

test('select does not assume mod sequences are supported without a response code', function () {
    $stream = new FakeStream;
    $stream->open();
    $stream->feed([
        '* OK Welcome to IMAP',
        '* OK [UIDVALIDITY 777] UIDs valid',
        'TAG1 OK SELECT completed',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');

    $result = $connection->select('INBOX');

    expect($result->highestModSequence())->toBeNull();
    expect($result->supportsModSequences())->toBeFalse();
});

test('quick resync selection includes the saved checkpoint', function () {
    $stream = new FakeStream;
    $stream->open();
    $stream->feed([
        '* OK Welcome to IMAP',
        '* 1 FETCH (UID 3 FLAGS (\\Seen) MODSEQ (43))',
        '* VANISHED (EARLIER) 2',
        'TAG1 OK SELECT completed',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');
    $result = $connection->select(
        'INBOX',
        new QuickResync(777, 42, [1, 2, 3, 7]),
    );

    $stream->assertWritten('TAG1 SELECT "INBOX" (QRESYNC (777 42 1:3,7))');
    expect($result->changes()->messages()[0]->uid())->toBe(3);
    expect($result->changes()->vanishedUids()->all())->toBe([2]);
});

test('folder selection events preserve large vanished ranges through serialization', function () {
    $connection = ImapConnection::fake([
        '* OK Welcome',
        '* VANISHED (EARLIER) 2:4294967295',
        'TAG1 OK SELECT completed',
    ]);
    $connection->connect('imap.example.com');

    $event = new FolderSelected('INBOX', $connection->select('INBOX', new QuickResync(777, 42)));
    $connection->disconnect();

    $restored = unserialize(serialize($event));
    $changes = $restored->selection()->changes();

    expect($changes->vanished()->sole()->earlier())->toBeTrue();
    expect($changes->vanishedUids()->take(3)->all())->toBe([2, 3, 4]);
    expect($changes->vanished()->forMessageSet('4294967295')->sole()->uids()->all())->toBe([4294967295]);
});

test('selection ignores response names in status text', function () {
    $connection = ImapConnection::fake([
        '* OK Welcome',
        '* 4 EXISTS',
        '* OK EXISTS updated',
        '* OK FETCH completed',
        'TAG1 OK SELECT completed',
    ]);
    $connection->connect('imap.example.com');

    $result = $connection->select('INBOX');

    expect($result->exists())->toBe(4);
    expect($result->changes()->messages())->toBeEmpty();
    expect($result->responses()->untagged('OK'))->toHaveCount(2);
    $connection->disconnect();
});

test('quick resync only applies changes after the previous folder closes', function () {
    $connection = ImapConnection::fake([
        '* OK Welcome',
        '* ENABLED QRESYNC', 'TAG1 OK ENABLE completed',
        '* OK [UIDVALIDITY 111]', 'TAG2 OK SELECT completed',
        '* 6 FETCH (UID 42 FLAGS (\\Seen) MODSEQ (44))',
        '* VANISHED 7:8',
        '* 2 RECENT',
        '* OK [CLOSED] Previous folder closed',
        '* 1 EXISTS',
        '* OK [UIDVALIDITY 222]',
        '* OK [HIGHESTMODSEQ 10]',
        '* Vanished (EARLIER) 3',
        '* 1 Fetch (UID 7 FLAGS (\\Flagged) MODSEQ (10))',
        'TAG3 OK SELECT completed',
    ]);
    $connection->connect('imap.example.com');
    $connection->enable('QRESYNC');
    $connection->select('INBOX');

    $result = $connection->select('Archive', new QuickResync(222, 9, [3, 7]));

    expect($result->changes()->vanishedUids()->all())->toBe([3]);
    expect($result->changes()->messages()->sole()->uid())->toBe(7);
    expect((string) $result->changes()->responses()->first())->toBe('* 1 EXISTS');
    expect($result->exists())->toBe(1);
    expect($result->recent())->toBeNull();
    expect($result->uidValidity())->toBe(222);
    expect($result->highestModSequence())->toBe(10);

    expect($result->responses()->fetches())->toHaveCount(2);
    expect($result->responses()->vanished())->toHaveCount(2);
    expect((string) $result->responses()->get(3))->toBe('* OK [CLOSED] Previous folder closed');
    expect((string) $result->responses()->last())->toBe('TAG3 OK SELECT completed');
    $connection->disconnect();
});

test('enable sends one or more capabilities', function () {
    $stream = new FakeStream;
    $stream->open();
    $stream->feed([
        '* OK Welcome to IMAP',
        '* ENABLED QRESYNC',
        'TAG1 OK ENABLE completed',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');

    $responses = $connection->enable('QRESYNC');

    $stream->assertWritten('TAG1 ENABLE QRESYNC');
    expect($responses->count())->toBe(1);
});

test('fetch changes returns changed and vanished messages', function () {
    $stream = new FakeStream;
    $stream->open();
    $stream->feed([
        '* OK Welcome to IMAP',
        '* 2 FETCH (UID 7 FLAGS (\\Seen) MODSEQ (43))',
        '* VANISHED (EARLIER) 3:4,6',
        'TAG1 OK FETCH completed',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');

    $changes = $connection->fetch([1, 2, 3, 4, 6, 7], 'FLAGS', modifiers: new ChangedSince(42, vanished: true));

    $stream->assertWritten('TAG1 UID FETCH 1:4,6:7 (FLAGS) (CHANGEDSINCE 42 VANISHED)');
    expect($changes->messages())->toHaveCount(1);
    expect($changes->messages()[0]->uid())->toBe(7);
    expect($changes->messages()[0]->flags())->toBe(['\\Seen']);
    expect($changes->messages()[0]->modSequence())->toBe(43);
    expect($changes->vanished())->toHaveCount(1);
    expect($changes->vanished()[0]->uids()->all())->toBe([3, 4, 6]);
    expect($changes->vanished()[0]->earlier())->toBeTrue();
    expect($changes->vanishedUids()->all())->toBe([3, 4, 6]);
});

test('conditional store returns updated messages', function () {
    $stream = new FakeStream;
    $stream->open();
    $stream->feed([
        '* OK Welcome to IMAP',
        '* 2 FETCH (UID 7 FLAGS (\\Seen \\Flagged) MODSEQ (44))',
        'TAG1 OK STORE completed',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');

    $result = $connection->store(7, '\\Flagged', modifiers: new UnchangedSince(43));

    $stream->assertWritten('TAG1 UID STORE 7 (UNCHANGEDSINCE 43) +FLAGS.SILENT (\\Flagged)');
    expect($result->response()->successful())->toBeTrue();
    expect($result->modified()->all())->toBe([]);
    expect($result->messages())->toHaveCount(1);
    expect($result->messages()[0]->modSequence())->toBe(44);
});

test('conditional store returns conflicting message uids', function () {
    $stream = new FakeStream;
    $stream->open();
    $stream->feed([
        '* OK Welcome to IMAP',
        'TAG1 NO [MODIFIED 8:9] Conditional STORE failed',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');

    $result = $connection->store([7, 8, 9], '\\Seen', modifiers: new UnchangedSince(43));

    expect($result->response()->successful())->toBeFalse();
    expect($result->modified()->all())->toBe([8, 9]);
});

test('mailbox enables qresync before selecting and keeps the folder selected', function () {
    $stream = new FakeStream;
    $stream->open();
    $stream->feed([
        '* OK Welcome to IMAP',
        'TAG1 OK Logged in',
        '* CAPABILITY IMAP4rev1 CONDSTORE QRESYNC',
        'TAG2 OK CAPABILITY completed',
        '* ENABLED QRESYNC',
        'TAG3 OK ENABLE completed',
        '* 3 EXISTS',
        '* OK [UIDVALIDITY 777] UIDs valid',
        '* OK [HIGHESTMODSEQ 42] Highest',
        'TAG4 OK SELECT completed',
    ]);

    $mailbox = Mailbox::make();
    $mailbox->connect(new ImapConnection($stream));
    $folder = new Folder($mailbox, 'INBOX');

    $selection = $folder->select(options: new QuickResync(777, 40, [1, 2, 3]));
    $folder->messages();
    $mailbox->enable('QRESYNC');

    $stream->assertWritten('TAG3 ENABLE QRESYNC');
    $stream->assertWritten('TAG4 SELECT "INBOX" (QRESYNC (777 40 1:3))');
    $stream->assertNotWritten('TAG5 SELECT');
    expect($selection->highestModSequence())->toBe(42);
});

test('mailbox does not select with qresync when the server does not enable it', function () {
    $stream = new FakeStream;
    $stream->feed([
        '* OK Ready',
        'TAG1 OK Logged in',
        '* CAPABILITY IMAP4rev1 ENABLE QRESYNC',
        'TAG2 OK CAPABILITY completed',
        '* ENABLED',
        'TAG3 OK ENABLE completed',
    ]);

    $mailbox = Mailbox::make();
    $mailbox->connect(new ImapConnection($stream));
    $folder = new Folder($mailbox, 'INBOX');

    expect(fn () => $folder->select(options: new QuickResync(777, 42)))->toThrow(
        ImapCapabilityException::class,
        'Unable to select folder with [QRESYNC]. IMAP server did not enable it.',
    );

    $stream->assertWritten('TAG3 ENABLE QRESYNC');
    $stream->assertNotWritten('TAG4 SELECT');
});

test('mailbox rejects enabling qresync after selecting a folder', function () {
    $stream = new FakeStream;
    $stream->feed([
        '* OK Ready',
        'TAG1 OK Logged in',
        'TAG2 OK SELECT completed',
        '* CAPABILITY IMAP4rev1 ENABLE QRESYNC',
        'TAG3 OK CAPABILITY completed',
    ]);
    $mailbox = Mailbox::make();
    $mailbox->connect(new ImapConnection($stream));
    $folder = new Folder($mailbox, 'INBOX');
    $folder->select();

    expect(fn () => $folder->select(options: new QuickResync(777, 42)))->toThrow(
        ImapCapabilityException::class,
        'Unable to enable capabilities while a folder is selected or examined. Reconnect before enabling them.',
    );
    $stream->assertNotWritten('ENABLE QRESYNC');
});

test('mailbox rejects enabling qresync after examining a folder', function () {
    $stream = new FakeStream;
    $stream->feed([
        '* OK Ready',
        'TAG1 OK Logged in',
        'TAG2 OK EXAMINE completed',
        '* CAPABILITY IMAP4rev1 ENABLE QRESYNC',
        'TAG3 OK CAPABILITY completed',
    ]);
    $mailbox = Mailbox::make();
    $mailbox->connect(new ImapConnection($stream));
    $folder = new Folder($mailbox, 'INBOX');
    $folder->examine();

    expect(fn () => $folder->select(options: new QuickResync(777, 42)))->toThrow(
        ImapCapabilityException::class,
        'Unable to enable capabilities while a folder is selected or examined. Reconnect before enabling them.',
    );
    $stream->assertNotWritten('ENABLE QRESYNC');
});

test('a saved query reselects its folder and fetches changes without searching first', function () {
    $stream = new FakeStream;
    $stream->open();
    $stream->feed([
        '* OK Welcome to IMAP',
        'TAG1 OK Logged in',
        '* 3 EXISTS',
        'TAG2 OK SELECT completed',
        'TAG3 OK SELECT completed',
        '* CAPABILITY IMAP4rev1 CONDSTORE',
        'TAG4 OK CAPABILITY completed',
        'TAG5 OK SELECT completed',
        '* 2 FETCH (UID 7 FLAGS (\\Seen) MODSEQ (43))',
        'TAG6 OK FETCH completed',
    ]);

    $mailbox = Mailbox::make();
    $mailbox->connect(new ImapConnection($stream));
    $inbox = new Folder($mailbox, 'INBOX');
    $inbox->select();
    $query = $inbox->messages();
    (new Folder($mailbox, 'Archive'))->select();

    $changes = $query->changesSince(42, [1, 2, 7]);

    $stream->assertWritten('TAG5 SELECT "INBOX"');
    $stream->assertWritten('TAG6 UID FETCH 1:2,7 (FLAGS) (CHANGEDSINCE 42)');
    $stream->assertNotWritten('UID SEARCH');
    expect($changes->messages()[0]->uid())->toBe(7);
});

test('qresync alone allows condstore selection and fetching changes without enabling qresync', function (): void {
    $connection = ImapConnection::fake([
        '* OK Ready',
        'TAG1 OK Logged in',
        '* CAPABILITY IMAP4rev1 ENABLE QRESYNC',
        'TAG2 OK CAPABILITY completed',
        '* OK [HIGHESTMODSEQ 42] Highest',
        'TAG3 OK SELECT completed',
        'TAG4 OK NOOP completed',
        '* 1 FETCH (UID 7 FLAGS (\\Seen) MODSEQ (43))',
        'TAG5 OK FETCH completed',
    ]);
    $mailbox = Mailbox::make();
    $mailbox->connect($connection);
    $folder = new Folder($mailbox, 'INBOX');

    $checkpoint = $folder->select(options: new CondStore);
    $changes = $folder->messages()->changesSince($checkpoint->highestModSequence(), 7);

    expect($changes->messages()->sole()->uid())->toBe(7);
    $connection->stream()->assertWritten('TAG3 SELECT "INBOX" (CONDSTORE)');
    $connection->stream()->assertWritten('TAG5 UID FETCH 7 (FLAGS) (CHANGEDSINCE 42)');
    $connection->stream()->assertNotWritten('ENABLE QRESYNC');
});

test('vanished synchronization requires qresync to be enabled before selection', function () {
    $stream = new FakeStream;
    $stream->feed([
        '* OK Ready',
        'TAG1 OK Logged in',
        '* CAPABILITY IMAP4rev1 ENABLE QRESYNC',
        'TAG2 OK CAPABILITY completed',
    ]);
    $mailbox = Mailbox::make();
    $mailbox->connect(new ImapConnection($stream));
    $query = (new Folder($mailbox, 'INBOX'))->messages();

    expect(fn () => $query->changesSince(42, [7], vanished: true))->toThrow(
        ImapCapabilityException::class,
        'Enable QRESYNC before selecting a folder to request vanished messages.',
    );
    $stream->assertNotWritten('ENABLE QRESYNC');
    $stream->assertNotWritten('UID FETCH');
});

test('vanished synchronization reuses qresync enabled before selection', function () {
    $stream = new FakeStream;
    $stream->feed([
        '* OK Ready',
        'TAG1 OK Logged in',
        '* CAPABILITY IMAP4rev1 ENABLE QRESYNC',
        'TAG2 OK CAPABILITY completed',
        '* ENABLED QRESYNC',
        'TAG3 OK ENABLE completed',
        'TAG4 OK SELECT completed',
        '* VANISHED (EARLIER) 7',
        'TAG5 OK FETCH completed',
        'TAG6 OK NOOP completed',
        'TAG7 OK FETCH completed',
    ]);
    $mailbox = Mailbox::make();
    $mailbox->connect(new ImapConnection($stream));
    $mailbox->enable('qresync');
    $mailbox->enable('QRESYNC');
    $query = (new Folder($mailbox, 'INBOX'))->messages();

    $result = $query->changesSince(42, [7], vanished: true);
    $query->changesSince(42, [7], vanished: true);

    expect($result->vanishedUids()->all())->toBe([7]);
    expect($mailbox->capabilities()->enabled('QRESYNC'))->toBeTrue();
    $stream->assertWritten('TAG3 ENABLE QRESYNC');
    $stream->assertWritten('TAG4 SELECT "INBOX"');
    $stream->assertWritten('TAG5 UID FETCH 7 (FLAGS) (CHANGEDSINCE 42 VANISHED)');
    $stream->assertWritten('TAG6 NOOP');
    $stream->assertWritten('TAG7 UID FETCH 7 (FLAGS) (CHANGEDSINCE 42 VANISHED)');
});

test('advertised qresync is not treated as enabled when the server does not acknowledge it', function () {
    $stream = new FakeStream;
    $stream->feed([
        '* OK Ready',
        'TAG1 OK Logged in',
        '* CAPABILITY IMAP4rev1 ENABLE QRESYNC',
        'TAG2 OK CAPABILITY completed',
        '* ENABLED',
        'TAG3 OK ENABLE completed',
    ]);
    $mailbox = Mailbox::make();
    $mailbox->connect(new ImapConnection($stream));
    $mailbox->enable('QRESYNC');
    $query = (new Folder($mailbox, 'INBOX'))->messages();

    expect($mailbox->capabilities()->enabled('QRESYNC'))->toBeFalse();
    expect(fn () => $query->changesSince(42, [7], vanished: true))->toThrow(ImapCapabilityException::class);
    $stream->assertNotWritten('UID FETCH');
});

test('the maximum rfc7162 checkpoint round trips without losing precision', function () {
    $stream = new FakeStream;
    $stream->feed([
        '* OK Ready',
        '* ENABLED QRESYNC',
        'TAG1 OK ENABLE completed',
        '* OK [HIGHESTMODSEQ 9223372036854775807] Highest',
        'TAG2 OK SELECT completed',
        '* 1 FETCH (UID 7 FLAGS () MODSEQ (9223372036854775807))',
        'TAG3 OK FETCH completed',
        'TAG4 OK STORE completed',
        'TAG5 OK SELECT completed',
    ]);
    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');
    $connection->enable('QRESYNC');
    $checkpoint = $connection->select('INBOX', new CondStore)->highestModSequence();
    $result = $connection->fetch(7, 'FLAGS', modifiers: new ChangedSince($checkpoint));
    $connection->store(7, '\\Seen', modifiers: new UnchangedSince($result->messages()[0]->modSequence()));
    $connection->select('INBOX', new QuickResync(777, $checkpoint));

    expect($checkpoint)->toBe(9223372036854775807);
    expect($result->messages()[0]->modSequence())->toBe($checkpoint);
    $stream->assertWritten('TAG3 UID FETCH 7 (FLAGS) (CHANGEDSINCE 9223372036854775807)');
    $stream->assertWritten('TAG4 UID STORE 7 (UNCHANGEDSINCE 9223372036854775807) +FLAGS.SILENT (\\Seen)');
    $stream->assertWritten('TAG5 SELECT "INBOX" (QRESYNC (777 9223372036854775807))');
});

test('empty synchronization sets return without capability checks or fetch commands', function (bool $vanished) {
    $stream = new FakeStream;
    $stream->feed([
        '* OK Ready',
        'TAG1 OK Logged in',
    ]);

    $mailbox = Mailbox::make();
    $mailbox->connect(new ImapConnection($stream));
    $folder = new Folder($mailbox, 'INBOX');

    $result = $folder->messages()->changesSince(0, [], vanished: $vanished);

    expect($result->messages())->toBeEmpty();
    expect($result->vanishedUids()->all())->toBe([]);
    expect($result->responses())->toBeEmpty();
    $stream->assertNotWritten('SELECT');
    $stream->assertNotWritten('CAPABILITY');
    $stream->assertNotWritten('FETCH');
})->with([false, true]);

test('large vanished ranges can be consumed without expanding the entire response', function () {
    $connection = ImapConnection::fake([
        '* OK Welcome',
        '* VANISHED (EARLIER) 1:4294967295',
        'TAG1 OK FETCH completed',
    ]);
    $connection->connect('imap.example.com');

    $result = $connection->fetch('1:*', 'FLAGS', modifiers: new ChangedSince(1, true));
    $connection->disconnect();

    expect($result->vanished()[0]->uids()->take(3)->all())->toBe([1, 2, 3]);

    $restored = unserialize(serialize($result));

    expect($restored->vanished()[0]->uids()->take(3)->all())->toBe([1, 2, 3]);
});

test('large modified ranges do not expand when checking a rejected store', function () {
    $connection = ImapConnection::fake([
        '* OK Welcome',
        'TAG1 NO [MODIFIED 1:4294967295] Conditional STORE failed',
    ]);
    $connection->connect('imap.example.com');

    $result = $connection->store('1:*', '\\Seen', modifiers: new UnchangedSince(1));
    $connection->disconnect();

    expect($result->response()->successful())->toBeFalse();
    expect($result->modified()->take(3)->all())->toBe([1, 2, 3]);

    $restored = unserialize(serialize($result));

    expect($restored->modified()->take(3)->all())->toBe([1, 2, 3]);
});
