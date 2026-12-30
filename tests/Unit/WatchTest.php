<?php

use Carbon\Carbon;
use DirectoryTree\Imap\Connection\ImapConnection;
use DirectoryTree\Imap\Connection\Streams\FakeStream;
use DirectoryTree\Imap\Exceptions\ImapCapabilityException;
use DirectoryTree\Imap\Exceptions\ImapConnectionClosedException;
use DirectoryTree\ImapEngine\Folder;
use DirectoryTree\ImapEngine\Idle\Events\EventInterface;
use DirectoryTree\ImapEngine\Idle\Events\FolderSelected;
use DirectoryTree\ImapEngine\Idle\Events\MessageExpunged;
use DirectoryTree\ImapEngine\Idle\Events\MessageFetched;
use DirectoryTree\ImapEngine\Idle\Events\MessagesExist;
use DirectoryTree\ImapEngine\Mailbox;
use DirectoryTree\ImapEngine\Watch;
use Tests\Support\ScriptedMailbox;
use Tests\Support\TimedImapConnection;

test('watchers report uidfetch changes without treating the uid as a sequence number', function () {
    $connection = ImapConnection::fake([
        '* PREAUTH [CAPABILITY IMAP4rev1 IDLE ENABLE UIDONLY] Ready',
        '* ENABLED UIDONLY', 'TAG1 OK ENABLE completed',
        'TAG2 OK SELECT completed',
        '+ idling', '* 42 UIDFETCH (FLAGS (\\Seen))',
    ]);
    $mailbox = Mailbox::make();
    $mailbox->connect($connection);
    $mailbox->enable('UIDONLY');
    $received = [];

    (new Watch($mailbox->inbox(), 30))->await(function (EventInterface $event) use (&$received) {
        $received[] = $event;

        return $event instanceof FolderSelected;
    });

    expect($received[1])->toBeInstanceOf(MessageFetched::class);
    expect($received[1]->sequenceNumber())->toBeNull();
    expect($received[1]->changes()->messages()->first()->uid())->toBe(42);
});

test('watcher delivers mailbox changes without fetching and closes when stopped', function () {
    $stream = new FakeStream;
    $stream->open();
    $stream->feed([
        '* OK [CAPABILITY IMAP4rev1] Welcome', 'TAG1 OK LOGIN completed',
        '* CAPABILITY IMAP4rev1 IDLE', 'TAG2 OK CAPABILITY completed',
        '* 1 EXISTS', '* OK [UIDVALIDITY 777]', 'TAG3 OK SELECT completed',
        '+ idling', '* 4 EXISTS', '* 2 FETCH (FLAGS (\\Seen))', '* 3 EXPUNGE',
    ]);
    $mailbox = new Mailbox;
    $mailbox->connect(new ImapConnection($stream));
    $folder = new Folder($mailbox, 'INBOX');
    $received = [];

    (new Watch($folder, 30))->await(function (EventInterface $event) use (&$received) {
        $received[] = $event;

        return ! $event instanceof MessageExpunged;
    });

    expect(array_map(fn (EventInterface $event) => $event::class, $received))->toBe([
        FolderSelected::class, MessagesExist::class, MessageFetched::class, MessageExpunged::class,
    ]);
    expect($received[0]->selection()->uidValidity())->toBe(777);
    expect($received[1]->count())->toBe(4);
    expect($stream->opened())->toBeFalse();
    $stream->assertNotWritten('FETCH');
    $stream->assertNotWritten('LOGOUT');
});

test('callback connection exceptions propagate instead of causing a reconnect', function (string $eventClass): void {
    $stream = new FakeStream;
    $stream->open();
    $stream->feed([
        '* OK [CAPABILITY IMAP4rev1] Welcome', 'TAG1 OK LOGIN completed',
        '* CAPABILITY IMAP4rev1 IDLE', 'TAG2 OK CAPABILITY completed',
        'TAG3 OK SELECT completed', '+ idling', '* 4 EXISTS',
    ]);
    $mailbox = new Mailbox;
    $mailbox->connect(new ImapConnection($stream));
    $folder = new Folder($mailbox, 'INBOX');
    $exception = new ImapConnectionClosedException('Application callback failed');

    expect(fn () => (new Watch($folder, 30))->await(function (EventInterface $event) use ($exception, $eventClass): void {
        if ($event instanceof $eventClass) {
            throw $exception;
        }
    }))->toThrow($exception);

    expect($stream->opened())->toBeFalse();
})->with([FolderSelected::class, MessagesExist::class]);

test('watcher reconnects when the server disconnects during setup', function (array $beforeDisconnect): void {
    $first = (new FakeStream)->disconnectWhenEmpty()->feed([
        '* OK [CAPABILITY IMAP4rev1] Welcome', 'TAG1 OK LOGIN completed',
        ...$beforeDisconnect,
    ]);
    $second = ImapConnection::fake([
        '* OK [CAPABILITY IMAP4rev1] Welcome', 'TAG1 OK LOGIN completed',
        '* CAPABILITY IMAP4rev1 IDLE', 'TAG2 OK CAPABILITY completed',
        '* OK [UIDVALIDITY 888]', 'TAG3 OK SELECT completed',
        '+ idling', '* 4 EXISTS',
    ]);
    $mailbox = new ScriptedMailbox(new ImapConnection($first), $second);
    $received = [];

    $mailbox->inbox()->events(function (EventInterface $event) use (&$received): bool {
        $received[] = $event;

        return ! $event instanceof MessagesExist;
    });

    expect($received)->toHaveCount(2)
        ->and($received[0])->toBeInstanceOf(FolderSelected::class)
        ->and($received[0]->selection()->uidValidity())->toBe(888)
        ->and($received[1]->count())->toBe(4)
        ->and($first->opened())->toBeFalse()
        ->and($second->connected())->toBeFalse();

    $first->assertNotWritten('IDLE');
    $second->stream()->assertWritten('TAG4 IDLE');
})->with([
    'during CAPABILITY' => [[]],
    'during SELECT' => [['* CAPABILITY IMAP4rev1 IDLE', 'TAG2 OK CAPABILITY completed', '* OK [UIDVALIDITY 777]']],
]);

test('watcher caps reconnect delays and resets them after a successful IDLE session', function (): void {
    $connections = [];

    for ($i = 0; $i < 7; $i++) {
        $connections[] = ImapConnection::fake([
            '* PREAUTH [CAPABILITY IMAP4rev1 IDLE] Ready',
            'TAG1 OK SELECT completed',
            '+ idling', '* BYE Restarting',
        ]);
    }

    $connections[] = ImapConnection::fake([
        '* PREAUTH [CAPABILITY IMAP4rev1 IDLE] Ready',
        'TAG1 OK SELECT completed',
        '+ idling', 'TAG2 OK IDLE completed',
        '+ idling', '* BYE Restarting',
    ]);
    $connections[] = ImapConnection::fake([
        '* PREAUTH [CAPABILITY IMAP4rev1 IDLE] Ready',
        'TAG1 OK SELECT completed',
        '+ idling', '* 4 EXISTS',
    ]);

    $mailbox = new ScriptedMailbox(...$connections);
    $watch = new class($mailbox->inbox(), 60) extends Watch
    {
        public array $delays = [];

        protected function wait(int $seconds): void
        {
            $this->delays[] = $seconds;
        }
    };

    $watch->await(fn (EventInterface $event): bool => ! $event instanceof MessagesExist);

    expect($watch->delays)->toBe([1, 2, 4, 8, 16, 30, 30, 1]);
});

test('watcher emits a fresh selection after reconnecting', function () {
    $first = new FakeStream;
    $first->open();
    $first->feed([
        '* OK [CAPABILITY IMAP4rev1] Welcome', 'TAG1 OK LOGIN completed',
        '* CAPABILITY IMAP4rev1 IDLE', 'TAG2 OK CAPABILITY completed',
        '* OK [UIDVALIDITY 777]', 'TAG3 OK SELECT completed',
        '+ idling', '* Bye Restarting',
    ]);
    $second = new FakeStream;
    $second->open();
    $second->feed([
        '* OK [CAPABILITY IMAP4rev1] Welcome', 'TAG1 OK LOGIN completed',
        '* CAPABILITY IMAP4rev1 IDLE', 'TAG2 OK CAPABILITY completed',
        '* OK [UIDVALIDITY 888]', 'TAG3 OK SELECT completed',
    ]);
    $mailbox = new ScriptedMailbox(new ImapConnection($first), new ImapConnection($second));
    $folder = new Folder($mailbox, 'Archive/Équipe & RH');
    $validities = [];

    (new Watch($folder, 30))->await(function (EventInterface $event) use (&$validities) {
        expect($event)->toBeInstanceOf(FolderSelected::class);
        expect($event->folder())->toBe('Archive/Équipe & RH');
        $validities[] = $event->selection()->uidValidity();

        return count($validities) < 2;
    });

    expect($validities)->toBe([777, 888]);
    expect($first->opened())->toBeFalse();
    expect($second->opened())->toBeFalse();
    $first->assertWritten('TAG3 SELECT "Archive/&AMk-quipe &- RH"');
    $first->assertNotWritten('LIST');
    $second->assertWritten('TAG3 SELECT "Archive/&AMk-quipe &- RH"');
    $second->assertNotWritten('LIST');
});

test('watcher checks for idle support again after reconnecting', function () {
    $first = ImapConnection::fake([
        '* OK [CAPABILITY IMAP4rev1] Welcome', 'TAG1 OK LOGIN completed',
        '* CAPABILITY IMAP4rev1 IDLE', 'TAG2 OK CAPABILITY completed',
        'TAG3 OK SELECT completed', '+ idling', '* BYE Restarting',
    ]);
    $second = ImapConnection::fake([
        '* OK [CAPABILITY IMAP4rev1] Welcome', 'TAG1 OK LOGIN completed',
        '* CAPABILITY IMAP4rev1', 'TAG2 OK CAPABILITY completed',
    ]);
    $mailbox = new ScriptedMailbox($first, $second);
    $folder = new Folder($mailbox, 'INBOX');

    expect(fn () => $folder->events(fn (EventInterface $event): bool => true))
        ->toThrow(ImapCapabilityException::class, 'IDLE');

    $first->stream()->assertWritten('TAG4 IDLE');
    $second->stream()->assertNotWritten('SELECT');
    expect($second->connected())->toBeFalse();
    expect($mailbox->connected())->toBeFalse();
});

test('watcher does not connect when stopped before starting', function (bool $callable) {
    $mailbox = new ScriptedMailbox;
    $received = [];
    $timeout = $callable ? fn () => false : 0;

    $mailbox->inbox()->events(function (EventInterface $event) use (&$received): void {
        $received[] = $event;
    }, $timeout);

    expect($received)->toBeEmpty();
})->with([
    'zero interval' => false,
    'stopped callback' => true,
]);

test('watcher honors renewal intervals longer than 29 minutes', function () {
    Carbon::setTestNow('2026-09-27 12:00:00');
    $stream = new FakeStream;
    $stream->open();
    $stream->feed([
        '* OK [CAPABILITY IMAP4rev1] Welcome', 'TAG1 OK LOGIN completed',
        '* CAPABILITY IMAP4rev1 IDLE', 'TAG2 OK CAPABILITY completed',
        'TAG3 OK SELECT completed',
        '+ idling', '* 4 EXISTS', '* 5 EXISTS', '* 3 EXPUNGE', 'TAG4 OK IDLE completed',
        '+ idling', '* 6 EXISTS',
    ]);
    $mailbox = new Mailbox;
    $mailbox->connect(new TimedImapConnection($stream));
    $folder = new Folder($mailbox, 'INBOX');
    $received = [];

    try {
        (new Watch($folder, 3600))->await(function (EventInterface $event) use ($stream, &$received) {
            $received[] = $event::class;

            if ($event instanceof MessagesExist && $event->count() === 4) {
                Carbon::setTestNow(Carbon::now()->addMinutes(30));
            }

            if ($event instanceof MessagesExist && $event->count() === 5) {
                $stream->assertNotWritten('DONE');
                Carbon::setTestNow(Carbon::now()->addMinutes(31));
            }

            return ! ($event instanceof MessagesExist && $event->count() === 6);
        });
    } finally {
        Carbon::setTestNow();
    }

    expect($received)->toBe([
        FolderSelected::class, MessagesExist::class, MessagesExist::class,
        MessageExpunged::class, MessagesExist::class,
    ]);
    $stream->assertWritten('DONE');
    $stream->assertWritten('TAG5 IDLE');
});

test('watcher reads the mailbox timeout when finishing idle', function () {
    Carbon::setTestNow('2026-09-27 12:00:00');
    $stream = new FakeStream;
    $stream->feed([
        '* OK [CAPABILITY IMAP4rev1] Welcome', 'TAG1 OK LOGIN completed',
        '* CAPABILITY IMAP4rev1 IDLE', 'TAG2 OK CAPABILITY completed',
        'TAG3 OK SELECT completed',
        '+ idling', '* 4 EXISTS', '* 3 EXPUNGE', 'TAG4 OK IDLE completed',
    ]);
    $mailbox = new class extends Mailbox
    {
        public int $timeout = 5;

        public function config(?string $key = null, mixed $default = null): mixed
        {
            return $key === 'timeout' ? $this->timeout : parent::config($key, $default);
        }
    };
    $completionTimeout = null;

    try {
        $mailbox->connect(new TimedImapConnection($stream));
        $folder = new Folder($mailbox, 'INBOX');

        (new Watch($folder, 30))->await(function (EventInterface $event) use ($mailbox, $stream, &$completionTimeout) {
            if ($event instanceof MessagesExist) {
                $mailbox->timeout = 90;
                Carbon::setTestNow(Carbon::now()->addSeconds(31));
            }

            if ($event instanceof MessageExpunged) {
                $completionTimeout = $stream->timeout();

                return false;
            }
        });

        expect($completionTimeout)->toBe(5);
        $stream->assertTimeoutSet(90);
        $stream->assertWritten('DONE');
    } finally {
        $mailbox->disconnect();
        Carbon::setTestNow();
    }
});

test('watcher renews busy idle sessions and preserves queued updates', function () {
    Carbon::setTestNow('2026-09-27 12:00:00');
    $stream = new FakeStream;
    $stream->open();
    $stream->feed([
        '* OK [CAPABILITY IMAP4rev1] Welcome', 'TAG1 OK LOGIN completed',
        '* CAPABILITY IMAP4rev1 IDLE', 'TAG2 OK CAPABILITY completed',
        'TAG3 OK SELECT completed',
        '+ idling', '* 4 EXISTS', '* 3 EXPUNGE', 'TAG4 OK IDLE completed',
        '+ idling', '* 5 EXISTS',
    ]);
    $mailbox = new Mailbox;
    $mailbox->connect(new TimedImapConnection($stream));
    $folder = new Folder($mailbox, 'INBOX');
    $received = [];

    try {
        (new Watch($folder, 30))->await(function (EventInterface $event) use (&$received) {
            $received[] = $event::class;

            if ($event instanceof MessagesExist && $event->count() === 4) {
                Carbon::setTestNow(Carbon::now()->addSeconds(31));
            }

            return ! ($event instanceof MessagesExist && $event->count() === 5);
        });
    } finally {
        Carbon::setTestNow();
    }

    expect($received)->toBe([FolderSelected::class, MessagesExist::class, MessageExpunged::class, MessagesExist::class]);
    $stream->assertWritten('DONE');
    $stream->assertWritten('TAG5 IDLE');
});
