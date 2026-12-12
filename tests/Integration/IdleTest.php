<?php

use DirectoryTree\ImapEngine\Connection\ImapConnection;
use DirectoryTree\ImapEngine\Connection\Streams\ImapStream;
use DirectoryTree\ImapEngine\Exceptions\ImapConnectionTimedOutException;
use DirectoryTree\ImapEngine\Folder;
use DirectoryTree\ImapEngine\Idle\Events\EventInterface;
use DirectoryTree\ImapEngine\Idle\Events\FolderSelected;
use DirectoryTree\ImapEngine\Idle\Events\MessageExpunged;
use DirectoryTree\ImapEngine\Idle\Events\MessageFetched;
use DirectoryTree\ImapEngine\Idle\Events\MessagesExist;
use DirectoryTree\ImapEngine\Message;
use DirectoryTree\ImapEngine\Watch;
use Tests\Support\IdleAcknowledgementLogger;

test('idle receives typed changes from another connection and stops on callback', function (string $operation, string $eventClass) {
    $writer = mailbox();
    $folder = $writer->folders()->create(uniqid('events-'));

    try {
        $uid = $folder->messages()->append("Subject: Existing\r\n\r\nBody")->uid();

        $mutation = function () use ($operation, $folder, $uid) {
            match ($operation) {
                'append' => $folder->messages()->append("Subject: Arrival\r\n\r\nBody"),
                'flags' => $folder->messages()->findOrFail($uid)->markSeen(),
                'expunge' => $folder->messages()->findOrFail($uid)->delete(),
            };

            if ($operation === 'expunge') {
                $folder->expunge([$uid]);
            }
        };

        // Mutate only after the real server acknowledges IDLE. No responses are mocked.
        $logger = new IdleAcknowledgementLogger($mutation);

        $reader = mailbox(['timeout' => 5]);

        $reader->connect(new ImapConnection(new ImapStream, $logger));

        $watched = new Folder($reader, $folder->path());
        $intervals = 0;

        $timeout = function () use (&$intervals) {
            return ++$intervals === 1 ? 5 : 0;
        };

        $events = [];

        (new Watch($watched, $timeout))->await(
            function (EventInterface $event) use (&$events, $eventClass) {
                $events[] = $event;

                return ! $event instanceof $eventClass;
            }
        );

        expect($logger->acknowledged)->toBeTrue();
        expect($intervals)->toBe(1);
        expect($events[0])->toBeInstanceOf(FolderSelected::class);

        $event = collect($events)->first(fn (EventInterface $event) => $event instanceof $eventClass);

        expect($event)->toBeInstanceOf($eventClass);
        expect($event->folder())->toBe($folder->path());

        if ($event instanceof MessagesExist) {
            expect($event->count())->toBe(2);
        } elseif ($event instanceof MessageFetched) {
            expect($event->changes()->messages()[0]->flags())->toContain('\\Seen');
        } else {
            expect($event->sequenceNumber())->toBe(1);
        }

        expect($reader->connected())->toBeFalse();

        $reader->reconnect();

        expect($watched->messages()->count())->toBe(match ($operation) {
            'append' => 2,
            'flags' => 1,
            'expunge' => 0,
        });
    } finally {
        $folder->delete();
    }
})->with([
    'new message' => ['append', MessagesExist::class],
    'changed flags' => ['flags', MessageFetched::class],
    'expunged message' => ['expunge', MessageExpunged::class],
]);

test('events select the original nested folder with an international name', function () {
    $mailbox = mailbox(['timeout' => 5]);
    $parent = $mailbox->folders()->create(uniqid('events-'));
    $folder = $mailbox->folders()->create($parent->path().$parent->delimiter().'Équipe & RH');

    try {
        $selected = null;

        $folder->events(function (EventInterface $event) use (&$selected) {
            $selected = $event;

            return false;
        });

        expect($selected)->toBeInstanceOf(FolderSelected::class);
        expect($selected->folder())->toBe($folder->path());
    } finally {
        $folder->delete();
        $parent->delete();
    }
});

test('polling delivers arrivals from the original nested folder with an international name', function () {
    $mailbox = mailbox(['timeout' => 5]);
    $parent = $mailbox->folders()->create(uniqid('poll-'));
    $folder = $mailbox->folders()->create($parent->path().$parent->delimiter().'Équipe & RH');

    try {
        $received = null;
        $arrival = null;

        $folder->poll(function (Message $message) use (&$received) {
            $received = $message;

            return false;
        }, frequency: function () use ($folder, &$arrival) {
            if ($arrival) {
                return false;
            }

            $arrival = $folder->messages()->append("Subject: Arrival\r\n\r\nBody");

            return 1;
        });

        expect($received)->toBeInstanceOf(Message::class);
        expect($received->uid())->toBe($arrival->uid());

        $polled = $received->folder();

        expect($polled->path())->toBe($folder->path());
        expect($polled->name())->toBe('Équipe & RH');
        expect($polled->delimiter())->toBe($folder->delimiter());
        expect($polled->attributes())->toBe($folder->attributes());
        expect($polled->mailbox())->not->toBe($mailbox);
        expect($polled->mailbox()->connected())->toBeFalse();
        expect($mailbox->connected())->toBeTrue();
    } finally {
        $folder->delete();
        $parent->delete();
    }
});

test('idle can finish after a quiet timeout and reuse the same connection', function () {
    $mailbox = mailbox(['timeout' => 5]);
    $folder = $mailbox->folders()->create(uniqid('idle-timeout-'));

    try {
        $folder->select();

        $connection = $mailbox->connection();
        $session = $connection->idle();

        try {
            foreach ($session->responses(1) as $response) {
                // Drain unsolicited selection updates until the IDLE deadline.
            }
        } catch (ImapConnectionTimedOutException) {
            // A quiet socket may reach its read timeout before the loop deadline.
        }

        expect($session->active())->toBeTrue();

        $session->finish(5);

        expect($session->active())->toBeFalse();
        expect($mailbox->connected())->toBeTrue();
        expect($mailbox->connection())->toBe($connection);
        expect($folder->messages()->count())->toBe(0);
    } finally {
        $folder->delete();
    }
});

test('folder events stop renewing when the timeout callback returns zero', function () {
    $mailbox = mailbox(['timeout' => 5]);
    $folder = $mailbox->folders()->create(uniqid('events-timeout-'));

    try {
        $intervals = 0;
        $events = [];

        $folder->events(function (EventInterface $event) use (&$events) {
            $events[] = $event;
        }, function () use (&$intervals) {
            return ++$intervals === 1 ? 1 : 0;
        });

        expect($intervals)->toBe(2);
        expect(collect($events)->whereInstanceOf(FolderSelected::class))->toHaveCount(1);
        expect($folder->messages()->count())->toBe(0);
    } finally {
        $folder->delete();
    }
});
