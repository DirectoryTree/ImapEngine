<?php

use DirectoryTree\Imap\Connection\ImapConnection;
use DirectoryTree\Imap\Connection\Streams\FakeStream;
use DirectoryTree\Imap\Exceptions\ImapCapabilityException;
use DirectoryTree\Imap\Selection\CondStore;
use DirectoryTree\Imap\Selection\QuickResync;
use DirectoryTree\ImapEngine\Folder;
use DirectoryTree\ImapEngine\Idle\Events\FolderSelected;
use DirectoryTree\ImapEngine\Mailbox;

test('folder selection events preserve large vanished ranges through serialization', function () {
    $connection = ImapConnection::fake([
        '* PREAUTH [CAPABILITY IMAP4rev1 ENABLE QRESYNC] Ready',
        '* ENABLED QRESYNC',
        'TAG1 OK ENABLE completed',
        '* VANISHED (EARLIER) 2:4294967295',
        'TAG2 OK SELECT completed',
    ]);
    $connection->connect('imap.example.com');
    $connection->enable('QRESYNC');

    $event = new FolderSelected('INBOX', $connection->select('INBOX', new QuickResync(777, 42)));
    $connection->disconnect();

    $restored = unserialize(serialize($event));
    $changes = $restored->selection()->changes();

    expect(collect($changes->vanished())->sole()->earlier())->toBeTrue();
    expect($changes->vanishedUids()->take(3)->all())->toBe([2, 3, 4]);
    expect(collect($changes->vanished()->forMessageSet('4294967295'))->sole()->uids()->all())->toBe([4294967295]);
});

test('mailbox enables qresync before selecting and keeps the folder selected', function () {
    $stream = new FakeStream;
    $stream->open();
    $stream->feed([
        '* OK [CAPABILITY IMAP4rev1] Welcome to IMAP',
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
        '* OK [CAPABILITY IMAP4rev1] Ready',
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
        'The IMAP server has not enabled [QRESYNC] on this connection.',
    );

    $stream->assertWritten('TAG3 ENABLE QRESYNC');
    $stream->assertNotWritten('TAG4 SELECT');
});

test('mailbox rejects enabling qresync after selecting a folder', function () {
    $stream = new FakeStream;
    $stream->feed([
        '* OK [CAPABILITY IMAP4rev1] Ready',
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
        '* OK [CAPABILITY IMAP4rev1] Ready',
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
        '* OK [CAPABILITY IMAP4rev1] Welcome to IMAP',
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
        '* OK [CAPABILITY IMAP4rev1] Ready',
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

    expect(collect($changes->messages())->sole()->uid())->toBe(7);
    $connection->stream()->assertWritten('TAG3 SELECT "INBOX" (CONDSTORE)');
    $connection->stream()->assertWritten('TAG5 UID FETCH 7 (FLAGS) (CHANGEDSINCE 42)');
    $connection->stream()->assertNotWritten('ENABLE QRESYNC');
});

test('vanished synchronization requires qresync to be enabled before selection', function () {
    $stream = new FakeStream;
    $stream->feed([
        '* OK [CAPABILITY IMAP4rev1] Ready',
        'TAG1 OK Logged in',
        '* CAPABILITY IMAP4rev1 ENABLE QRESYNC',
        'TAG2 OK CAPABILITY completed',
    ]);
    $mailbox = Mailbox::make();
    $mailbox->connect(new ImapConnection($stream));
    $query = (new Folder($mailbox, 'INBOX'))->messages();

    expect(fn () => $query->changesSince(42, [7], vanished: true))->toThrow(
        ImapCapabilityException::class,
        'The IMAP server has not enabled [QRESYNC] on this connection.',
    );
    $stream->assertNotWritten('ENABLE QRESYNC');
    $stream->assertNotWritten('UID FETCH');
});

test('vanished synchronization reuses qresync enabled before selection', function () {
    $stream = new FakeStream;
    $stream->feed([
        '* OK [CAPABILITY IMAP4rev1] Ready',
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
    expect($mailbox->capabilities()->isEnabled('QRESYNC'))->toBeTrue();
    $stream->assertWritten('TAG3 ENABLE QRESYNC');
    $stream->assertWritten('TAG4 SELECT "INBOX"');
    $stream->assertWritten('TAG5 UID FETCH 7 (FLAGS) (CHANGEDSINCE 42 VANISHED)');
    $stream->assertWritten('TAG6 NOOP');
    $stream->assertWritten('TAG7 UID FETCH 7 (FLAGS) (CHANGEDSINCE 42 VANISHED)');
});

test('advertised qresync is not treated as enabled when the server does not acknowledge it', function () {
    $stream = new FakeStream;
    $stream->feed([
        '* OK [CAPABILITY IMAP4rev1] Ready',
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

    expect($mailbox->capabilities()->isEnabled('QRESYNC'))->toBeFalse();
    expect(fn () => $query->changesSince(42, [7], vanished: true))->toThrow(ImapCapabilityException::class);
    $stream->assertNotWritten('UID FETCH');
});

test('empty synchronization sets return without capability checks or fetch commands', function (bool $vanished) {
    $stream = new FakeStream;
    $stream->feed([
        '* OK [CAPABILITY IMAP4rev1] Ready',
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
