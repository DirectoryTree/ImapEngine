<?php

use DirectoryTree\Imap\Connection\ImapConnection;
use DirectoryTree\Imap\Connection\Streams\FakeStream;
use DirectoryTree\Imap\Exceptions\Exception;
use DirectoryTree\Imap\Exceptions\ImapCapabilityException;
use DirectoryTree\Imap\Exceptions\ImapCommandException;
use DirectoryTree\Imap\Exceptions\ImapConnectionClosedException;
use DirectoryTree\ImapEngine\Folder;
use DirectoryTree\ImapEngine\Idle\Events\EventInterface;
use DirectoryTree\ImapEngine\Idle\Events\FolderSelected;
use DirectoryTree\ImapEngine\Idle\Events\MessagesExist;
use DirectoryTree\ImapEngine\Mailbox;
use DirectoryTree\ImapEngine\MessageInterface;
use DirectoryTree\ImapEngine\MessageQuery;
use Tests\Support\ScriptedMailbox;

test('manually constructed folders use their default metadata without connecting', function () {
    $mailbox = new ScriptedMailbox;
    $folder = new Folder($mailbox, 'Archive/Receipts');

    expect($folder->name())->toBe('Receipts');
    expect($folder->attributes())->toBe([]);
    expect($folder->delimiter())->toBe('/');
    expect($mailbox->connected())->toBeFalse();
});

test('lazy folders encode their UTF-8 path only when loading metadata', function (): void {
    $connection = ImapConnection::fake([
        '* OK [CAPABILITY IMAP4rev1] Welcome', 'TAG1 OK LOGIN completed',
        '* CAPABILITY IMAP4rev1', 'TAG2 OK CAPABILITY completed',
        '* LIST (\\HasNoChildren) "." "Archive.&AMk-quipe &- RH"', 'TAG3 OK LIST completed',
    ]);
    $mailbox = new ScriptedMailbox($connection);
    $folder = Folder::lazy($mailbox, 'Archive.Équipe & RH');

    expect($folder->path())->toBe('Archive.Équipe & RH');
    expect($mailbox->connected())->toBeFalse();

    expect($folder->name())->toBe('Équipe & RH');
    expect($folder->attributes())->toBe(['\\HasNoChildren']);
    expect($folder->delimiter())->toBe('.');
    expect($folder->toArray()['path'])->toBe('Archive.Équipe & RH');
    $connection->stream()->assertWritten('TAG3 LIST "" "Archive.&AMk-quipe &- RH"');
    $connection->disconnect();
});

test('lazy UTF-8 folders preserve names that look like modified UTF-7', function (): void {
    $connection = ImapConnection::fake([
        '* OK [CAPABILITY IMAP4rev1] Welcome', 'TAG1 OK Logged in',
        '* CAPABILITY IMAP4rev1 ENABLE UTF8=ACCEPT', 'TAG2 OK CAPABILITY completed',
        '* ENABLED UTF8=ACCEPT', 'TAG3 OK ENABLE completed',
        '* LIST (\\HasNoChildren) "." "Archive.&AMk- &-"', 'TAG4 OK LIST completed',
    ]);
    $mailbox = Mailbox::make();
    $mailbox->connect($connection);
    $mailbox->enable('UTF8=ACCEPT');

    $folder = Folder::lazy($mailbox, 'Archive.&AMk- &-');

    expect($folder->name())->toBe('&AMk- &-')
        ->and($folder->attributes())->toBe(['\\HasNoChildren']);
    $connection->stream()->assertWritten('TAG4 LIST "" "Archive.&AMk- &-"');
});

test('lazy folders retry failed lookups and cache empty attributes', function (): void {
    $connection = ImapConnection::fake([
        '* OK [CAPABILITY IMAP4rev1] Welcome', 'TAG1 OK LOGIN completed',
        'TAG2 NO LIST failed',
        '* LIST () "." "INBOX"', 'TAG3 OK LIST completed',
    ]);
    $inbox = (new ScriptedMailbox($connection))->inbox();

    expect(fn (): string => $inbox->delimiter())->toThrow(ImapCommandException::class);

    expect($inbox->attributes())->toBe([])
        ->and($inbox->delimiter())->toBe('.')
        ->and($inbox->attributes())->toBe([]);

    $connection->stream()->assertWritten('TAG2 LIST "" "INBOX"');
    $connection->stream()->assertWritten('TAG3 LIST "" "INBOX"');
    $connection->stream()->assertNotWritten('TAG4 LIST');
    $connection->disconnect();
});

test('serialized folders retain loaded metadata without reconnecting', function (): void {
    $connection = ImapConnection::fake([
        '* OK [CAPABILITY IMAP4rev1] Welcome', 'TAG1 OK LOGIN completed',
        '* LIST (\\HasChildren) "." "INBOX"', 'TAG2 OK LIST completed',
    ]);
    $inbox = (new ScriptedMailbox($connection))->inbox();

    expect($inbox->attributes())->toBe(['\\HasChildren']);
    $connection->disconnect();

    $restored = unserialize(serialize($inbox));

    expect($restored->attributes())->toBe(['\\HasChildren'])
        ->and($restored->delimiter())->toBe('.')
        ->and($restored->mailbox()->connected())->toBeFalse();
});

test('cloned lazy folders load metadata independently', function (): void {
    $dedicated = ImapConnection::fake([
        '* OK [CAPABILITY IMAP4rev1] Welcome', 'TAG1 OK LOGIN completed',
        '* LIST () "." "Archive.Sent"', 'TAG2 OK LIST completed',
    ]);
    $original = ImapConnection::fake([
        '* OK [CAPABILITY IMAP4rev1] Welcome', 'TAG1 OK LOGIN completed',
        '* LIST (\\HasNoChildren) "." "Archive.Sent"', 'TAG2 OK LIST completed',
    ]);
    $folder = Folder::lazy(new ScriptedMailbox($dedicated, $original), 'Archive.Sent');
    $clone = clone $folder;

    expect($clone->name())->toBe('Sent')
        ->and($folder->mailbox()->connected())->toBeFalse();

    expect($folder->attributes())->toBe(['\\HasNoChildren'])
        ->and($clone->attributes())->toBe([]);

    $dedicated->disconnect();
    $original->disconnect();
});

test('cloning a folder opens an independent connection only when needed', function () {
    $original = ImapConnection::fake([
        '* OK [CAPABILITY IMAP4rev1] Welcome', 'TAG1 OK LOGIN completed',
        'TAG2 OK SELECT completed',
    ]);
    $dedicated = ImapConnection::fake([
        '* OK [CAPABILITY IMAP4rev1] Welcome', 'TAG1 OK LOGIN completed',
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
        '* OK [CAPABILITY IMAP4rev1] Welcome', 'TAG1 OK LOGIN completed',
        '* CAPABILITY IMAP4rev1', 'TAG2 OK CAPABILITY completed',
        '* OK [UIDVALIDITY 1]', '* OK [UIDNEXT 10]', 'TAG3 OK SELECT completed',
        'TAG4 OK NOOP completed',
        '* SEARCH 7 9', 'TAG5 OK SEARCH completed',
        '* 2 FETCH (UID 7 FLAGS (\\Seen))', '* 3 FETCH (UID 9 FLAGS ())', 'TAG6 OK FETCH completed',
        '* BYE Logging out', 'TAG7 OK LOGOUT completed',
    ]);
    $watching = new FakeStream;
    $watching->feed([
        '* OK [CAPABILITY IMAP4rev1] Welcome', 'TAG1 OK LOGIN completed',
        '* CAPABILITY IMAP4rev1 IDLE', 'TAG2 OK CAPABILITY completed',
        '* 1 EXISTS', '* OK [UIDVALIDITY 1]', '* OK [UIDNEXT 7]', 'TAG3 OK SELECT completed',
        '+ idling', '* 3 EXISTS',
    ]);
    $mailbox = new ScriptedMailbox(new ImapConnection($watching), new ImapConnection($application));
    $folder = new Folder($mailbox, 'Archive/Équipe & RH');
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
        expect($application->opened())->toBe($retrieve);
        expect($watching->opened())->toBeFalse();
        $watching->assertWritten('TAG2 CAPABILITY');
        $watching->assertWritten('TAG3 SELECT "Archive/&AMk-quipe &- RH"');
        $watching->assertNotWritten('LIST');
        if ($retrieve) {
            $application->assertWritten('TAG2 CAPABILITY');
            $application->assertWritten('TAG3 SELECT "Archive/&AMk-quipe &- RH"');
            $application->assertWritten('UID FETCH');
            $application->assertWritten('SEEN');
        } else {
            $application->assertNotWritten('LOGIN');
            $application->assertNotWritten('CAPABILITY');
        }
        $watching->assertNotWritten('FETCH');
        $watching->assertNotWritten('LOGOUT');
    } finally {
        $mailbox->disconnect();
    }
})->with(['retrieve arrivals' => true, 'observe count only' => false]);

test('folder idle preserves or replaces the arrival cursor after reconnecting', function (int $validity, int $uidNext, int $expectedUid) {
    $application = new FakeStream;
    $application->feed([
        '* OK [CAPABILITY IMAP4rev1] Welcome', 'TAG1 OK LOGIN completed',
        "* OK [UIDVALIDITY {$validity}]", 'TAG2 OK SELECT completed',
        'TAG3 OK NOOP completed',
        "* SEARCH {$expectedUid}", 'TAG4 OK SEARCH completed',
        "* 2 FETCH (UID {$expectedUid} FLAGS ())", 'TAG5 OK FETCH completed',
        '* BYE Logging out', 'TAG6 OK LOGOUT completed',
    ]);
    $watching = new FakeStream;
    $watching->feed([
        '* OK [CAPABILITY IMAP4rev1] Welcome', 'TAG1 OK LOGIN completed',
        '* CAPABILITY IMAP4rev1 IDLE', 'TAG2 OK CAPABILITY completed',
        '* 1 EXISTS', '* OK [UIDVALIDITY 1]', '* OK [UIDNEXT 7]', 'TAG3 OK SELECT completed',
        '+ idling', '* BYE Restarting',
    ]);
    $reconnected = new FakeStream;
    $reconnected->feed([
        '* OK [CAPABILITY IMAP4rev1] Welcome', 'TAG1 OK LOGIN completed',
        '* CAPABILITY IMAP4rev1 IDLE', 'TAG2 OK CAPABILITY completed',
        '* 2 EXISTS', "* OK [UIDVALIDITY {$validity}]", "* OK [UIDNEXT {$uidNext}]", 'TAG3 OK SELECT completed',
        '+ idling', '* 3 EXISTS',
    ]);
    $mailbox = new ScriptedMailbox(new ImapConnection($watching), new ImapConnection($reconnected), new ImapConnection($application));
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
        $mailbox->disconnect();
    }
})->with([
    'same validity preserves the cursor' => [1, 10, 9],
    'changed validity replaces the cursor' => [2, 3, 3],
]);

test('polling delivers messages without connecting the application mailbox', function () {
    $polling = ImapConnection::fake([
        '* OK [CAPABILITY IMAP4rev1] Welcome', 'TAG1 OK LOGIN completed',
        '* OK [UIDNEXT 2]', 'TAG2 OK SELECT completed',
        '* OK [UIDNEXT 3]', 'TAG3 OK SELECT completed',
        'TAG4 OK NOOP completed',
        '* SEARCH 2', 'TAG5 OK SEARCH completed',
        '* 2 FETCH (UID 2 FLAGS ())', 'TAG6 OK FETCH completed',
        '* BYE Logging out', 'TAG7 OK LOGOUT completed',
    ]);
    $mailbox = new ScriptedMailbox($polling);
    $received = [];

    $mailbox->inbox()->poll(function (MessageInterface $message) use (&$received): bool {
        $received[] = $message->uid();

        return false;
    }, frequency: 1);

    expect($received)->toBe([2]);
    expect($mailbox->connected())->toBeFalse();
    expect($polling->connected())->toBeFalse();
});

test('folder polling propagates callback exceptions', function (string $exceptionClass) {
    $application = new FakeStream;
    $application->feed(['* OK [CAPABILITY IMAP4rev1] Welcome', 'TAG1 OK LOGIN completed']);
    $polling = new FakeStream;
    $polling->feed([
        '* OK [CAPABILITY IMAP4rev1] Welcome', 'TAG1 OK LOGIN completed',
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
        '* OK [CAPABILITY IMAP4rev1] Welcome to IMAP',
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
        ['*', 'OK', ['UIDVALIDITY', '777'], 'UIDs valid'],
    ]);
});

test('examining a folder excludes updates from the previous folder', function () {
    $connection = ImapConnection::fake([
        '* OK [CAPABILITY IMAP4rev1] Welcome', 'TAG1 OK Logged in',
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

test('manually constructed folders treat their path as UTF-8', function (string $name): void {
    $mailbox = Mailbox::make();
    $folder = new Folder($mailbox, "[Gmail]/{$name}");

    expect($folder->path())->toBe("[Gmail]/{$name}")
        ->and($folder->name())->toBe($name)
        ->and($mailbox->connected())->toBeFalse();
})->with(['Привет', 'Привет_你好_こんにちは', '&AMk- &-']);

test('it returns quota data for the mailbox', function () {
    $mailbox = Mailbox::make([
        'username' => 'foo',
        'password' => 'bar',
    ]);

    $mailbox->connect(ImapConnection::fake([
        '* OK [CAPABILITY IMAP4rev1] Welcome to IMAP',
        'TAG1 OK Logged in',
        '* CAPABILITY IMAP4rev1 LITERAL+ UIDPLUS SORT IDLE MOVE QUOTA',
        'TAG2 OK CAPABILITY completed',
        '* QUOTA "INBOX" (STORAGE 54 512)',
        '* QUOTA "INBOX" (MESSAGE 12 1024)',
        'TAG3 OK GETQUOTAROOT completed',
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
        '* OK [CAPABILITY IMAP4rev1] Welcome to IMAP',
        'TAG1 OK Logged in',
        '* CAPABILITY IMAP4rev1 LITERAL+ UIDPLUS SORT IDLE MOVE QUOTA',
        'TAG2 OK CAPABILITY completed',
        'TAG3 OK GETQUOTAROOT completed',
    ]));

    expect($mailbox->inbox()->quota())->toBe([]);
});

test('it returns quota data for the mailbox when there are multiple resources', function () {
    $mailbox = Mailbox::make([
        'username' => 'foo',
        'password' => 'bar',
    ]);

    $mailbox->connect(ImapConnection::fake([
        '* OK [CAPABILITY IMAP4rev1] Welcome to IMAP',
        'TAG1 OK Logged in',
        '* CAPABILITY IMAP4rev1 LITERAL+ UIDPLUS SORT IDLE MOVE QUOTA',
        'TAG2 OK CAPABILITY completed',
        '* QUOTA "FOO" (STORAGE 54 512)',
        '* QUOTA "FOO" (MESSAGE 12 1024)',
        '* QUOTA "BAR" (STORAGE 10 1024)',
        '* QUOTA "BAR" (MESSAGE 5 1024)',
        'TAG3 OK GETQUOTAROOT completed',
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
        '* OK [CAPABILITY IMAP4rev1] Welcome to IMAP',
        'TAG1 OK Logged in',
        '* CAPABILITY IMAP4rev1 LITERAL+ UIDPLUS SORT IDLE MOVE QUOTA',
        'TAG2 OK CAPABILITY completed',
        '* QUOTA "FOO" (STORAGE 54 512 MESSAGE 12 1024)',
        '* QUOTA "BAR" (STORAGE 10 1024 MESSAGE 5 1024)',
        'TAG3 OK GETQUOTAROOT completed',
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
        '* OK [CAPABILITY IMAP4rev1] Welcome to IMAP',
        'TAG1 OK Logged in',
        '* CAPABILITY IMAP4rev1 LITERAL+ UIDPLUS SORT IDLE MOVE',
        'TAG2 OK CAPABILITY completed',
    ]));

    $mailbox->inbox()->quota();
})->throws(ImapCapabilityException::class);

test('examining a folder invalidates the previous writable selection', function (string $path) {
    $stream = new FakeStream;
    $stream->feed([
        '* OK [CAPABILITY IMAP4rev1] Ready',
        'TAG1 OK [CAPABILITY IMAP4rev1] Logged in',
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
        '* OK [CAPABILITY IMAP4rev1] Ready',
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

test('changing the selection directly on the connection invalidates the cached folder', function (string $method): void {
    $connection = ImapConnection::fake([
        '* PREAUTH [CAPABILITY IMAP4rev1 UNSELECT] Ready',
        'TAG1 OK SELECT completed',
        'TAG2 OK Command completed',
        'TAG3 OK SELECT completed',
    ]);
    $mailbox = new Mailbox;
    $mailbox->connect($connection);
    $inbox = $mailbox->inbox();

    $selection = $inbox->select();
    $connection->{$method}();

    expect($mailbox->selected($inbox))->toBeFalse();
    expect($inbox->select())->not->toBe($selection);
    $connection->stream()->assertWritten('TAG3 SELECT "INBOX"');
})->with(['select', 'examine', 'unselect', 'close']);

test('a query reselects its folder if the server closes it during NOOP', function (): void {
    $connection = ImapConnection::fake([
        '* PREAUTH [CAPABILITY IMAP4rev1] Ready',
        'TAG1 OK SELECT completed',
        '* OK [CLOSED] Mailbox closed',
        'TAG2 OK NOOP completed',
        'TAG3 OK SELECT completed',
        '* SEARCH 7',
        'TAG4 OK SEARCH completed',
    ]);
    $mailbox = new Mailbox;
    $mailbox->connect($connection);
    $inbox = $mailbox->inbox();
    $inbox->select();

    expect($inbox->messages()->count())->toBe(1);
    $connection->stream()->assertWritten('TAG2 NOOP');
    $connection->stream()->assertWritten('TAG3 SELECT "INBOX"');
    $connection->stream()->assertWritten('TAG4 UID SEARCH ALL');
});

test('a query uses the replacement connection when the server signs off during NOOP', function (): void {
    $first = ImapConnection::fake([
        '* PREAUTH [CAPABILITY IMAP4rev1] Ready',
        'TAG1 OK SELECT completed',
        '* BYE Closing',
        'TAG2 OK NOOP completed',
    ]);
    $second = ImapConnection::fake([
        '* PREAUTH [CAPABILITY IMAP4rev1] Ready',
        'TAG1 OK SELECT completed',
        '* SEARCH 7',
        'TAG2 OK SEARCH completed',
    ]);
    $inbox = (new ScriptedMailbox($first, $second))->inbox();
    $inbox->select();

    expect($inbox->messages()->count())->toBe(1);
    $first->stream()->assertWritten('TAG2 NOOP');
    $second->stream()->assertWritten('TAG1 SELECT "INBOX"');
    $second->stream()->assertWritten('TAG2 UID SEARCH ALL');
});

test('the folder connection selects its folder only when needed', function () {
    $connection = ImapConnection::fake([
        '* OK [CAPABILITY IMAP4rev1] Welcome', 'TAG1 OK LOGIN completed',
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

test('status returns uppercase field names regardless of server casing', function (): void {
    $connection = ImapConnection::fake([
        '* PREAUTH Ready',
        '* STATUS "INBOX" (messages 5 Unseen 0 uidnext 26 UidValidity 42)',
        'TAG1 OK STATUS completed',
    ]);
    $mailbox = Mailbox::make();
    $mailbox->connect($connection);

    expect($mailbox->inbox()->status())->toBe([
        'MESSAGES' => '5',
        'UNSEEN' => '0',
        'UIDNEXT' => '26',
        'UIDVALIDITY' => '42',
    ]);
});

test('expunge selects its own folder before removing messages', function (?int $uid) {
    $connection = ImapConnection::fake([
        '* OK [CAPABILITY IMAP4rev1] Welcome', 'TAG1 OK LOGIN completed',
        'TAG2 OK SELECT completed', 'TAG3 OK SELECT completed',
        '* 2 EXPUNGE', 'TAG4 OK EXPUNGE completed',
    ]);
    $mailbox = new Mailbox;
    $mailbox->connect($connection);
    (new Folder($mailbox, 'Other'))->select();

    expect((new Folder($mailbox, 'INBOX'))->expunge($uid)->sequenceNumbers())->toBe([2]);
    $connection->stream()->assertWritten('TAG3 SELECT "INBOX"');
    $connection->stream()->assertWritten($uid === null ? "TAG4 EXPUNGE\r\n" : "TAG4 UID EXPUNGE 7\r\n");
    $connection->disconnect();
})->with([null, 7]);

test('expunge returns only expunged sequence numbers from mixed server responses', function (?int $uid) {
    $connection = ImapConnection::fake([
        '* OK [CAPABILITY IMAP4rev1] Welcome', 'TAG1 OK LOGIN completed', 'TAG2 OK SELECT completed',
        '* 12 EXISTS', '* 4 FETCH (UID 42 FLAGS ())', '* VANISHED 9:10',
        '* OK EXPUNGE completed', '* 3 Expunge', '* 5 EXPUNGE',
        'TAG3 OK EXPUNGE completed',
    ]);
    $mailbox = new Mailbox;
    $mailbox->connect($connection);

    expect((new Folder($mailbox, 'INBOX'))->expunge($uid)->sequenceNumbers())->toBe([3, 5]);
    $connection->disconnect();
})->with([null, 42]);

test('qresync expunge preserves vanished uids and raw updates', function (?int $uid) {
    $connection = ImapConnection::fake([
        '* OK [CAPABILITY IMAP4rev1] Welcome', 'TAG1 OK LOGIN completed',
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
    expect($result->responses()->untagged())->toHaveCount(3);
    expect((string) $result->responses()->last())->toBe('TAG5 OK EXPUNGE completed');
    $connection->disconnect();
})->with([null, 42]);

test('expunge preserves repeated sequence positions', function () {
    $connection = ImapConnection::fake([
        '* OK [CAPABILITY IMAP4rev1] Welcome', 'TAG1 OK LOGIN completed', 'TAG2 OK SELECT completed',
        '* 3 EXPUNGE', '* 3 EXPUNGE', 'TAG3 OK EXPUNGE completed',
    ]);
    $mailbox = new Mailbox;
    $mailbox->connect($connection);

    expect((new Folder($mailbox, 'INBOX'))->expunge()->sequenceNumbers())->toBe([3, 3]);
    $connection->disconnect();
});
