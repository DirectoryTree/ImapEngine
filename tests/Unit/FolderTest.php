<?php

use DirectoryTree\ImapEngine\Connection\ImapConnection;
use DirectoryTree\ImapEngine\Connection\Streams\FakeStream;
use DirectoryTree\ImapEngine\Exceptions\Exception;
use DirectoryTree\ImapEngine\Exceptions\ImapCapabilityException;
use DirectoryTree\ImapEngine\Exceptions\ImapCommandException;
use DirectoryTree\ImapEngine\Exceptions\ImapConnectionClosedException;
use DirectoryTree\ImapEngine\Folder;
use DirectoryTree\ImapEngine\Idle\Events\EventInterface;
use DirectoryTree\ImapEngine\Idle\Events\FolderSelected;
use DirectoryTree\ImapEngine\Idle\Events\MessagesExist;
use DirectoryTree\ImapEngine\Mailbox;
use DirectoryTree\ImapEngine\MessageInterface;
use DirectoryTree\ImapEngine\MessageQuery;
use Tests\Support\ScriptedMailbox;

test('cloning a folder opens an independent connection only when needed', function () {
    $original = ImapConnection::fake([
        '* OK Welcome', 'TAG1 OK LOGIN completed',
        'TAG2 OK SELECT completed',
    ]);
    $dedicated = ImapConnection::fake([
        '* OK Welcome', 'TAG1 OK LOGIN completed',
        'TAG2 OK SELECT completed',
        '* BYE Logging out', 'TAG3 OK LOGOUT completed',
    ]);
    $mailbox = new ScriptedMailbox($original, $dedicated);
    $folder = new Folder($mailbox, 'INBOX');
    $folder->select();

    $clone = clone $folder;

    expect($clone->is($folder))->toBeTrue();
    expect($clone->mailbox()->connected())->toBeFalse();
    expect($clone->mailbox()->selected($clone))->toBeFalse();
    expect($clone->connection())->toBe($dedicated);

    $clone->mailbox()->disconnect();

    expect($mailbox->connected())->toBeTrue();
    expect($mailbox->selected($folder))->toBeTrue();
    expect($folder->connection())->toBe($original);
    $original->disconnect();
});

test('folder idle retrieves arrivals while events only delivers notifications', function (bool $retrieve) {
    $application = new FakeStream;
    $application->feed([
        '* OK Welcome', 'TAG1 OK LOGIN completed',
        '* CAPABILITY IMAP4rev1 IDLE', 'TAG2 OK CAPABILITY completed',
        '* OK [UIDVALIDITY 1]', '* OK [UIDNEXT 10]', 'TAG3 OK SELECT completed',
        'TAG4 OK NOOP completed',
        '* SEARCH 7 9', 'TAG5 OK SEARCH completed',
        '* 2 FETCH (UID 7 FLAGS (\\Seen))', '* 3 FETCH (UID 9 FLAGS ())', 'TAG6 OK FETCH completed',
    ]);
    $watching = new FakeStream;
    $watching->feed([
        '* OK Welcome', 'TAG1 OK LOGIN completed',
        '* 1 EXISTS', '* OK [UIDVALIDITY 1]', '* OK [UIDNEXT 7]', 'TAG2 OK SELECT completed',
        '+ idling', '* 3 EXISTS',
    ]);
    $mailbox = new ScriptedMailbox(new ImapConnection($application), new ImapConnection($watching));
    $folder = new Folder($mailbox, 'Archive/&AMk-quipe &- RH');
    $received = [];
    $uids = [];

    try {
        if ($retrieve) {
            $folder->idle(function (MessageInterface $message) use (&$uids) {
                $uids[] = $message->uid();

                return $message->uid() !== 9;
            }, function (MessageQuery $query) {
                return $query->seen();
            });
        } else {
            $folder->events(function (EventInterface $event) use (&$received, $application) {
                $received[] = $event::class;
                $application->assertNotWritten('SELECT');
                $application->assertNotWritten('SEARCH');
                $application->assertNotWritten('FETCH');

                return ! $event instanceof MessagesExist;
            });
        }

        expect($received)->toBe($retrieve ? [] : [FolderSelected::class, MessagesExist::class]);
        expect($uids)->toBe($retrieve ? [7, 9] : []);
        expect($application->opened())->toBeTrue();
        expect($watching->opened())->toBeFalse();
        $watching->assertWritten('TAG2 SELECT "Archive/&AMk-quipe &- RH"');
        $watching->assertNotWritten('LIST');
        if ($retrieve) {
            $application->assertWritten('TAG3 SELECT "Archive/&AMk-quipe &- RH"');
            $application->assertWritten('UID FETCH');
            $application->assertWritten('SEEN');
        } else {
            $application->assertNotWritten('UID FETCH');
        }
        $watching->assertNotWritten('FETCH');
        $watching->assertNotWritten('LOGOUT');
    } finally {
        $mailbox->connection()->disconnect();
        $mailbox->disconnect();
    }
})->with(['retrieve arrivals' => true, 'observe count only' => false]);

test('folder idle preserves or replaces the arrival cursor after reconnecting', function (int $validity, int $uidNext, int $expectedUid) {
    $application = new FakeStream;
    $application->feed([
        '* OK Welcome', 'TAG1 OK LOGIN completed',
        '* CAPABILITY IMAP4rev1 IDLE', 'TAG2 OK CAPABILITY completed',
        "* OK [UIDVALIDITY {$validity}]", 'TAG3 OK SELECT completed',
        'TAG4 OK NOOP completed',
        "* SEARCH {$expectedUid}", 'TAG5 OK SEARCH completed',
        "* 2 FETCH (UID {$expectedUid} FLAGS ())", 'TAG6 OK FETCH completed',
    ]);
    $watching = new FakeStream;
    $watching->feed([
        '* OK Welcome', 'TAG1 OK LOGIN completed',
        '* 1 EXISTS', '* OK [UIDVALIDITY 1]', '* OK [UIDNEXT 7]', 'TAG2 OK SELECT completed',
        '+ idling', '* BYE Restarting',
    ]);
    $reconnected = new FakeStream;
    $reconnected->feed([
        '* OK Welcome', 'TAG1 OK LOGIN completed',
        '* 2 EXISTS', "* OK [UIDVALIDITY {$validity}]", "* OK [UIDNEXT {$uidNext}]", 'TAG2 OK SELECT completed',
        '+ idling', '* 3 EXISTS',
    ]);
    $mailbox = new ScriptedMailbox(new ImapConnection($application), new ImapConnection($watching), new ImapConnection($reconnected));
    $folder = new Folder($mailbox, 'INBOX');
    $uids = [];
    $attempts = 0;

    try {
        $folder->idle(function (MessageInterface $message) use (&$uids) {
            $uids[] = $message->uid();

            return false;
        }, timeout: function () use (&$attempts) {
            return ++$attempts <= 2 ? 300 : false;
        });

        expect($uids)->toBe([$expectedUid]);
        $start = $validity === 1 ? 7 : $uidNext;
        $application->assertWritten("UID SEARCH UID {$start}:*");
        $watching->assertNotWritten('FETCH');
        $reconnected->assertNotWritten('FETCH');
    } finally {
        $mailbox->connection()->disconnect();
        $mailbox->disconnect();
    }
})->with([
    'same validity preserves the cursor' => [1, 10, 9],
    'changed validity replaces the cursor' => [2, 3, 3],
]);

test('folder polling propagates callback exceptions', function (string $exceptionClass) {
    $application = new FakeStream;
    $application->feed(['* OK Welcome', 'TAG1 OK LOGIN completed']);
    $polling = new FakeStream;
    $polling->feed([
        '* OK Welcome', 'TAG1 OK LOGIN completed',
        '* OK [UIDNEXT 2]', 'TAG2 OK SELECT completed',
        '* OK [UIDNEXT 3]', 'TAG3 OK SELECT completed',
        'TAG4 OK NOOP completed',
        '* SEARCH 2', 'TAG5 OK SEARCH completed',
        '* 2 FETCH (UID 2 FLAGS ())', 'TAG6 OK FETCH completed',
    ]);
    $mailbox = new ScriptedMailbox(new ImapConnection($application), new ImapConnection($polling));
    $mailbox->connect();
    $folder = new Folder($mailbox, 'INBOX');
    $exception = new $exceptionClass('Application callback failed');

    try {
        expect(fn () => $folder->poll(function () use ($exception) {
            throw $exception;
        }, frequency: 1))->toThrow($exception);
    } finally {
        $mailbox->connection()->disconnect();
        $mailbox->disconnect();
    }
})->with([
    RuntimeException::class,
    Exception::class,
    ImapConnectionClosedException::class,
]);

test('it examines a folder using the typed selection result', function () {
    $mailbox = Mailbox::make();
    $mailbox->connect(ImapConnection::fake([
        '* OK Welcome to IMAP',
        'TAG1 OK Logged in',
        '* 3 EXISTS',
        '* OK [UIDVALIDITY 777] UIDs valid',
        'TAG2 OK EXAMINE completed',
    ]));

    $result = (new Folder($mailbox, 'INBOX'))->examine();

    expect($result->exists())->toBe(3);
    expect($result->uidValidity())->toBe(777);
    expect($result->responses()->untagged()->toArray())->toBe([
        ['*', '3', 'EXISTS'],
        ['*', 'OK', ['UIDVALIDITY', '777'], 'UIDs', 'valid'],
    ]);
});

test('examining a folder excludes updates from the previous folder', function () {
    $connection = ImapConnection::fake([
        '* OK Welcome', 'TAG1 OK Logged in',
        'TAG2 OK SELECT completed',
        '* 4 EXISTS',
        '* OK [closed] Previous folder closed',
        '* 1 EXISTS',
        '* OK [UIDVALIDITY 222]',
        'TAG3 OK EXAMINE completed',
    ]);
    $mailbox = new Mailbox;
    $mailbox->connect($connection);
    (new Folder($mailbox, 'INBOX'))->select();

    $result = (new Folder($mailbox, 'Archive'))->examine();

    expect($result->exists())->toBe(1);
    expect($result->responses()->untagged('EXISTS'))->toHaveCount(2);
    expect($result->changes()->responses()->untagged()->toArray())->toBe([
        ['*', '1', 'EXISTS'],
        ['*', 'OK', ['UIDVALIDITY', '222']],
    ]);
    $connection->disconnect();
});

test('it properly decodes name from UTF-7', function () {
    $mailbox = Mailbox::make();

    // Create a folder with a UTF-7 encoded name.
    $folder = new Folder(
        mailbox: $mailbox,
        path: '[Gmail]/&BBoEPgRABDcEOAQ9BDA-',
        attributes: ['\\HasNoChildren'],
        delimiter: '/'
    );

    // The name should be decoded to UTF-8.
    expect($folder->name())->toBe('Корзина');

    // The path should remain as is (UTF-7 encoded).
    expect($folder->path())->toBe('[Gmail]/&BBoEPgRABDcEOAQ9BDA-');
});

test('it preserves existing UTF-8 characters in folder names', function () {
    $mailbox = Mailbox::make();

    // Create a folder with a name that already contains UTF-8 characters.
    $utf8FolderName = 'Привет';

    $folder = new Folder(
        mailbox: $mailbox,
        path: '[Gmail]/'.$utf8FolderName,
        attributes: ['\\HasNoChildren'],
        delimiter: '/'
    );

    // The name should remain unchanged
    expect($folder->name())->toBe($utf8FolderName);

    // Test with a mix of UTF-8 characters from different languages.
    $mixedUtf8FolderName = 'Привет_你好_こんにちは';

    $mixedFolder = new Folder(
        mailbox: $mailbox,
        path: '[Gmail]/'.$mixedUtf8FolderName,
        attributes: ['\\HasNoChildren'],
        delimiter: '/'
    );

    // The name should remain unchanged.
    expect($mixedFolder->name())->toBe($mixedUtf8FolderName);
});

test('it returns quota data for the mailbox', function () {
    $mailbox = Mailbox::make([
        'username' => 'foo',
        'password' => 'bar',
    ]);

    $mailbox->connect(ImapConnection::fake([
        '* OK Welcome to IMAP',
        'TAG1 OK Logged in',
        '* LIST (\\HasNoChildren) "/" "INBOX"',
        'TAG2 OK LIST completed',
        '* CAPABILITY IMAP4rev1 LITERAL+ UIDPLUS SORT IDLE MOVE QUOTA',
        'TAG3 OK CAPABILITY completed',
        '* QUOTA "INBOX" (STORAGE 54 512)',
        '* QUOTA "INBOX" (MESSAGE 12 1024)',
        'TAG4 OK GETQUOTAROOT completed',
    ]));

    expect($mailbox->inbox()->quota())
        ->toBeArray()
        ->toMatchArray([
            'INBOX' => [
                'STORAGE' => [
                    'usage' => 54,
                    'limit' => 512,
                ],
                'MESSAGE' => [
                    'usage' => 12,
                    'limit' => 1024,
                ],
            ],
        ]);
});

test('it returns quota data for the mailbox when there are no quotas', function () {
    $mailbox = Mailbox::make([
        'username' => 'foo',
        'password' => 'bar',
    ]);

    $mailbox->connect(ImapConnection::fake([
        '* OK Welcome to IMAP',
        'TAG1 OK Logged in',
        '* LIST (\\HasNoChildren) "/" "INBOX"',
        'TAG2 OK LIST completed',
        '* CAPABILITY IMAP4rev1 LITERAL+ UIDPLUS SORT IDLE MOVE QUOTA',
        'TAG3 OK CAPABILITY completed',
        'TAG4 OK GETQUOTAROOT completed',
    ]));

    expect($mailbox->inbox()->quota())->toBe([]);
});

test('it returns quota data for the mailbox when there are multiple resources', function () {
    $mailbox = Mailbox::make([
        'username' => 'foo',
        'password' => 'bar',
    ]);

    $mailbox->connect(ImapConnection::fake([
        '* OK Welcome to IMAP',
        'TAG1 OK Logged in',
        '* LIST (\\HasNoChildren) "/" "INBOX"',
        'TAG2 OK LIST completed',
        '* CAPABILITY IMAP4rev1 LITERAL+ UIDPLUS SORT IDLE MOVE QUOTA',
        'TAG3 OK CAPABILITY completed',
        '* QUOTA "FOO" (STORAGE 54 512)',
        '* QUOTA "FOO" (MESSAGE 12 1024)',
        '* QUOTA "BAR" (STORAGE 10 1024)',
        '* QUOTA "BAR" (MESSAGE 5 1024)',
        'TAG4 OK GETQUOTAROOT completed',
    ]));

    expect($mailbox->inbox()->quota())
        ->toBeArray()
        ->toMatchArray([
            'FOO' => [
                'STORAGE' => [
                    'usage' => 54,
                    'limit' => 512,
                ],
                'MESSAGE' => [
                    'usage' => 12,
                    'limit' => 1024,
                ],
            ],
            'BAR' => [
                'STORAGE' => [
                    'usage' => 10,
                    'limit' => 1024,
                ],
                'MESSAGE' => [
                    'usage' => 5,
                    'limit' => 1024,
                ],
            ],
        ]);
});

test('it returns quota data for the mailbox when there are multiple resources in the same list data', function () {
    $mailbox = Mailbox::make([
        'username' => 'foo',
        'password' => 'bar',
    ]);

    $mailbox->connect(ImapConnection::fake([
        '* OK Welcome to IMAP',
        'TAG1 OK Logged in',
        '* LIST (\\HasNoChildren) "/" "INBOX"',
        'TAG2 OK LIST completed',
        '* CAPABILITY IMAP4rev1 LITERAL+ UIDPLUS SORT IDLE MOVE QUOTA',
        'TAG3 OK CAPABILITY completed',
        '* QUOTA "FOO" (STORAGE 54 512 MESSAGE 12 1024)',
        '* QUOTA "BAR" (STORAGE 10 1024 MESSAGE 5 1024)',
        'TAG4 OK GETQUOTAROOT completed',
    ]));

    expect($mailbox->inbox()->quota())
        ->toBeArray()
        ->toMatchArray([
            'FOO' => [
                'STORAGE' => [
                    'usage' => 54,
                    'limit' => 512,
                ],
                'MESSAGE' => [
                    'usage' => 12,
                    'limit' => 1024,
                ],
            ],
            'BAR' => [
                'STORAGE' => [
                    'usage' => 10,
                    'limit' => 1024,
                ],
                'MESSAGE' => [
                    'usage' => 5,
                    'limit' => 1024,
                ],
            ],
        ]);
});

test('it throws an imap capability exception when inspecting quotas when the imap server does not support quotas', function () {
    $mailbox = Mailbox::make([
        'username' => 'foo',
        'password' => 'bar',
    ]);

    $mailbox->connect(ImapConnection::fake([
        '* OK Welcome to IMAP',
        'TAG1 OK Logged in',
        '* LIST (\\HasNoChildren) "/" "INBOX"',
        'TAG2 OK LIST completed',
        '* CAPABILITY IMAP4rev1 LITERAL+ UIDPLUS SORT IDLE MOVE',
        'TAG3 OK CAPABILITY completed',
    ]));

    $mailbox->inbox()->quota();
})->throws(ImapCapabilityException::class);

test('examining a folder invalidates the previous writable selection', function (string $path) {
    $stream = new FakeStream;
    $stream->feed([
        '* OK Ready',
        'TAG1 OK Logged in',
        '* OK [UIDVALIDITY 100] Valid',
        'TAG2 OK [READ-WRITE] SELECT completed',
        '* OK [UIDVALIDITY 200] Valid',
        'TAG3 OK [READ-ONLY] EXAMINE completed',
        '* OK [UIDVALIDITY 300] Valid',
        'TAG4 OK [READ-WRITE] SELECT completed',
        '* SEARCH 7',
        'TAG5 OK SEARCH completed',
    ]);

    $mailbox = Mailbox::make();
    $mailbox->connect(new ImapConnection($stream));
    $inbox = new Folder($mailbox, 'INBOX');
    $examined = new Folder($mailbox, $path);

    expect($inbox->select()->uidValidity())->toBe(100);
    $examined->examine();

    expect($mailbox->selected($inbox))->toBeFalse();
    expect($mailbox->selected($examined))->toBeFalse();
    expect($inbox->messages()->count())->toBe(1);
    expect($inbox->select()->uidValidity())->toBe(300);

    $stream->assertWritten('TAG3 EXAMINE "'.$path.'"');
    $stream->assertWritten('TAG4 SELECT "INBOX"');
    $stream->assertWritten('TAG5 UID SEARCH ALL');
})->with(['Archive', 'INBOX']);

test('failed examination still invalidates the previous selection', function () {
    $stream = new FakeStream;
    $stream->feed([
        '* OK Ready',
        'TAG1 OK Logged in',
        'TAG2 OK SELECT completed',
        'TAG3 NO Mailbox unavailable',
        '* OK [UIDVALIDITY 300] Valid',
        'TAG4 OK SELECT completed',
    ]);

    $mailbox = Mailbox::make();
    $mailbox->connect(new ImapConnection($stream));
    $inbox = new Folder($mailbox, 'INBOX');
    $missing = new Folder($mailbox, 'Missing');

    $inbox->select();
    expect(fn () => $missing->examine())->toThrow(ImapCommandException::class);
    expect($mailbox->selected($inbox))->toBeFalse();
    expect($inbox->select()->uidValidity())->toBe(300);

    $stream->assertWritten('TAG4 SELECT "INBOX"');
});

test('the folder connection selects its folder only when needed', function () {
    $connection = ImapConnection::fake([
        '* OK Welcome', 'TAG1 OK LOGIN completed',
        'TAG2 OK SELECT completed', 'TAG3 OK SELECT completed',
    ]);
    $mailbox = new Mailbox;
    $mailbox->connect($connection);
    $inbox = new Folder($mailbox, 'INBOX');
    (new Folder($mailbox, 'Archive'))->select();

    expect($inbox->connection())->toBe($connection);
    expect($mailbox->selected($inbox))->toBeTrue();
    expect($inbox->connection())->toBe($connection);

    $connection->stream()->assertWritten('TAG3 SELECT "INBOX"');
    $connection->stream()->assertNotWritten('TAG4 SELECT');
    $connection->disconnect();
});

test('expunge selects its own folder before removing messages', function (?int $uid) {
    $connection = ImapConnection::fake([
        '* OK Welcome', 'TAG1 OK LOGIN completed',
        'TAG2 OK SELECT completed', 'TAG3 OK SELECT completed',
        '* 2 EXPUNGE', 'TAG4 OK EXPUNGE completed',
    ]);
    $mailbox = new Mailbox;
    $mailbox->connect($connection);
    (new Folder($mailbox, 'Other'))->select();

    expect((new Folder($mailbox, 'INBOX'))->expunge($uid)->sequenceNumbers()->all())->toBe([2]);
    $connection->stream()->assertWritten('TAG3 SELECT "INBOX"');
    $connection->stream()->assertWritten($uid === null ? "TAG4 EXPUNGE\r\n" : "TAG4 UID EXPUNGE 7\r\n");
    $connection->disconnect();
})->with([null, 7]);

test('expunge returns only expunged sequence numbers from mixed server responses', function (?int $uid) {
    $connection = ImapConnection::fake([
        '* OK Welcome', 'TAG1 OK LOGIN completed', 'TAG2 OK SELECT completed',
        '* 12 EXISTS', '* 4 FETCH (UID 42 FLAGS ())', '* VANISHED 9:10',
        '* OK EXPUNGE completed', '* 3 Expunge', '* 5 EXPUNGE',
        'TAG3 OK EXPUNGE completed',
    ]);
    $mailbox = new Mailbox;
    $mailbox->connect($connection);

    expect((new Folder($mailbox, 'INBOX'))->expunge($uid)->sequenceNumbers()->all())->toBe([3, 5]);
    $connection->disconnect();
})->with([null, 42]);

test('qresync expunge preserves vanished uids and raw updates', function (?int $uid) {
    $connection = ImapConnection::fake([
        '* OK Welcome', 'TAG1 OK LOGIN completed',
        '* CAPABILITY IMAP4rev1 ENABLE QRESYNC', 'TAG2 OK CAPABILITY completed',
        '* ENABLED QRESYNC', 'TAG3 OK ENABLE completed',
        'TAG4 OK SELECT completed',
        '* 9 EXISTS', '* VANISHED 42:43', '* VANISHED 43,45', 'TAG5 OK EXPUNGE completed',
    ]);
    $mailbox = new Mailbox;
    $mailbox->connect($connection);
    $mailbox->enable('QRESYNC');
    $result = (new Folder($mailbox, 'INBOX'))->expunge($uid);

    expect($result->sequenceNumbers())->toBeEmpty();
    expect($result->vanishedUids()->all())->toBe([42, 43, 45]);
    expect($result->vanished())->toHaveCount(2);
    expect($result->responses())->toHaveCount(3);
    $connection->disconnect();
})->with([null, 42]);

test('expunge preserves repeated sequence positions', function () {
    $connection = ImapConnection::fake([
        '* OK Welcome', 'TAG1 OK LOGIN completed', 'TAG2 OK SELECT completed',
        '* 3 EXPUNGE', '* 3 EXPUNGE', 'TAG3 OK EXPUNGE completed',
    ]);
    $mailbox = new Mailbox;
    $mailbox->connect($connection);

    expect((new Folder($mailbox, 'INBOX'))->expunge()->sequenceNumbers()->all())->toBe([3, 3]);
    $connection->disconnect();
});
