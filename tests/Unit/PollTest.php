<?php

use DirectoryTree\Imap\Connection\ImapConnection;
use DirectoryTree\Imap\Connection\Streams\FakeStream;
use DirectoryTree\Imap\Exceptions\Exception;
use DirectoryTree\Imap\Exceptions\ImapConnectionClosedException;
use DirectoryTree\ImapEngine\Folder;
use DirectoryTree\ImapEngine\MessageInterface;
use DirectoryTree\ImapEngine\MessageQueryInterface;
use DirectoryTree\ImapEngine\Poll;
use Tests\Support\ScriptedMailbox;

test('poll propagates callback exceptions without reconnecting', function (string $exceptionClass) {
    $connection = ImapConnection::fake([
        '* OK [CAPABILITY IMAP4rev1] Welcome', 'TAG1 OK LOGIN completed',
        '* OK [UIDNEXT 1]', 'TAG2 OK SELECT completed',
        '* OK [UIDNEXT 2]', 'TAG3 OK SELECT completed',
        'TAG4 OK NOOP completed',
        '* SEARCH 1', 'TAG5 OK SEARCH completed',
        '* 1 FETCH (UID 1 FLAGS ())', 'TAG6 OK FETCH completed',
        '* BYE Logging out', 'TAG7 OK LOGOUT completed',
    ]);
    $mailbox = new ScriptedMailbox($connection);
    $folder = new Folder($mailbox, 'INBOX');
    $exception = new $exceptionClass('Callback failed');

    expect(fn () => (new Poll($folder, 1))->start(function () use ($exception) {
        throw $exception;
    }))->toThrow($exception);

    expect($mailbox->connected())->toBeFalse();
    expect($connection->stream()->opened())->toBeFalse();
    $connection->stream()->assertWritten('TAG7 LOGOUT');
})->with([RuntimeException::class, Exception::class, ImapConnectionClosedException::class]);

test('poll retries the initial UID lookup before calling the frequency callback', function (): void {
    $first = (new FakeStream)->disconnectWhenEmpty()->feed([
        '* PREAUTH [CAPABILITY IMAP4rev1] Ready',
        '* OK [UIDVALIDITY 1]', 'TAG1 OK SELECT completed',
        'TAG2 OK NOOP completed',
    ]);
    $second = ImapConnection::fake([
        '* PREAUTH [CAPABILITY IMAP4rev1] Ready',
        '* OK [UIDVALIDITY 1]', 'TAG1 OK SELECT completed',
        'TAG2 OK NOOP completed',
        '* SEARCH 2 6', 'TAG3 OK SEARCH completed',
        '* OK [UIDVALIDITY 1]', '* OK [UIDNEXT 8]', 'TAG4 OK SELECT completed',
        'TAG5 OK NOOP completed',
        '* SEARCH 7', 'TAG6 OK SEARCH completed',
        '* 3 FETCH (UID 7 FLAGS ())', 'TAG7 OK FETCH completed',
        '* BYE Logging out', 'TAG8 OK LOGOUT completed',
    ]);
    $folder = new Folder(new ScriptedMailbox(new ImapConnection($first), $second), 'INBOX');
    $poll = new Poll($folder, function () use ($second): int {
        $second->stream()->assertWritten('TAG3 UID SEARCH ALL');

        return 1;
    });
    $received = [];

    $poll->start(function (MessageInterface $message) use (&$received): bool {
        $received[] = $message->uid();

        return false;
    });

    expect($received)->toBe([7]);
    $first->assertWritten('TAG3 UID SEARCH ALL');
    $second->stream()->assertWritten('TAG6 UID SEARCH UID 7:*');
    expect($second->stream()->opened())->toBeFalse();
});

test('poll still reconnects when retrieving messages loses the connection', function () {
    $first = (new FakeStream)->disconnectWhenEmpty()->feed([
        '* OK [CAPABILITY IMAP4rev1] Welcome', 'TAG1 OK LOGIN completed',
        '* CAPABILITY IMAP4rev1', 'TAG2 OK CAPABILITY completed',
        '* OK [UIDVALIDITY 1]', '* OK [UIDNEXT 1]', 'TAG3 OK SELECT completed',
        '* OK [UIDVALIDITY 1]', 'TAG4 OK SELECT completed',
        'TAG5 OK NOOP completed',
    ]);
    $second = ImapConnection::fake([
        '* OK [CAPABILITY IMAP4rev1] Welcome', 'TAG1 OK LOGIN completed',
        '* CAPABILITY IMAP4rev1', 'TAG2 OK CAPABILITY completed',
        '* OK [UIDVALIDITY 1]', '* OK [UIDNEXT 2]', 'TAG3 OK SELECT completed',
        '* OK [UIDVALIDITY 1]', 'TAG4 OK SELECT completed',
        'TAG5 OK NOOP completed',
        '* SEARCH 1', 'TAG6 OK SEARCH completed',
        '* 1 FETCH (UID 1 FLAGS ())', 'TAG7 OK FETCH completed',
        '* BYE Logging out', 'TAG8 OK LOGOUT completed',
    ]);
    $mailbox = new ScriptedMailbox(new ImapConnection($first), $second);
    $folder = new Folder($mailbox, 'Archive/Équipe & RH');
    $received = [];

    (new Poll($folder, 1))->start(function (MessageInterface $message) use (&$received) {
        $received[] = $message->uid();

        return false;
    });

    expect($received)->toBe([1]);
    expect($mailbox->connected())->toBeFalse();
    $first->assertNotWritten('LIST');
    $first->assertWritten('TAG3 SELECT "Archive/&AMk-quipe &- RH"');
    $first->assertWritten('TAG6 UID SEARCH UID 1:*');
    $second->stream()->assertNotWritten('LIST');
    $second->stream()->assertWritten('TAG3 SELECT "Archive/&AMk-quipe &- RH"');
    $second->stream()->assertWritten('TAG6 UID SEARCH UID 1:*');
    expect($second->stream()->opened())->toBeFalse();
});

test('poll stops immediately on false and resumes after the delivered message', function (): void {
    $connection = ImapConnection::fake([
        '* OK [CAPABILITY IMAP4rev1] Welcome', 'TAG1 OK LOGIN completed',
        '* OK [UIDNEXT 1]', 'TAG2 OK SELECT completed',
        '* OK [UIDNEXT 3]', 'TAG3 OK SELECT completed',
        'TAG4 OK NOOP completed',
        '* SEARCH 1 2', 'TAG5 OK SEARCH completed',
        '* 1 FETCH (UID 1 FLAGS ())', '* 2 FETCH (UID 2 FLAGS ())', 'TAG6 OK FETCH completed',
        '* BYE Logging out', 'TAG7 OK LOGOUT completed',
    ]);
    $second = ImapConnection::fake([
        '* PREAUTH [CAPABILITY IMAP4rev1] Ready',
        '* OK [UIDNEXT 3]', 'TAG1 OK SELECT completed',
        '* OK [UIDNEXT 3]', 'TAG2 OK SELECT completed',
        'TAG3 OK NOOP completed',
        '* SEARCH 2', 'TAG4 OK SEARCH completed',
        '* 2 FETCH (UID 2 FLAGS ())', 'TAG5 OK FETCH completed',
        '* BYE Logging out', 'TAG6 OK LOGOUT completed',
    ]);
    $mailbox = new ScriptedMailbox($connection, $second);
    $poll = new Poll(new Folder($mailbox, 'INBOX'), 60);
    $received = [];

    $callback = function (MessageInterface $message) use (&$received): bool {
        $received[] = $message->uid();

        return false;
    };

    $poll->start($callback);

    expect($received)->toBe([1]);
    expect($mailbox->connected())->toBeFalse();
    expect($connection->stream()->opened())->toBeFalse();
    $connection->stream()->assertWritten('TAG7 LOGOUT');

    $poll->start($callback);

    $second->stream()->assertWritten('TAG4 UID SEARCH UID 2:*');
    expect($received)->toBe([1, 2]);
});

test('poll uses the highest existing UID when the server omits UIDNEXT', function () {
    $connection = ImapConnection::fake([
        '* OK [CAPABILITY IMAP4rev1] Welcome', 'TAG1 OK LOGIN completed',
        '* OK [UIDVALIDITY 1]', 'TAG2 OK SELECT completed',
        'TAG3 OK NOOP completed',
        '* SEARCH 2 6', 'TAG4 OK SEARCH completed',
        '* OK [UIDVALIDITY 1]', '* OK [UIDNEXT 10]', 'TAG5 OK SELECT completed',
        'TAG6 OK NOOP completed',
        '* SEARCH 9 7', 'TAG7 OK SEARCH completed',
        '* 4 FETCH (UID 9 FLAGS ())', '* 3 FETCH (UID 7 FLAGS ())', 'TAG8 OK FETCH completed',
        '* BYE Logging out', 'TAG9 OK LOGOUT completed',
    ]);
    $folder = new Folder(new ScriptedMailbox($connection), 'INBOX');
    $received = [];

    (new Poll($folder, 1))->start(function (MessageInterface $message) use (&$received) {
        $received[] = $message->uid();

        return $message->uid() !== 9;
    }, fn (MessageQueryInterface $query) => $query->unseen()->orderByUid('desc'));

    expect($received)->toBe([7, 9]);
    $connection->stream()->assertWritten('TAG4 UID SEARCH ALL');
    $connection->stream()->assertWritten('TAG7 UID SEARCH UNSEEN UID 7:*');
});

test('poll preserves or resets its uid baseline when selecting again', function (int $validity, int $uidNext, array $expected) {
    $connection = ImapConnection::fake([
        '* OK [CAPABILITY IMAP4rev1] Welcome', 'TAG1 OK LOGIN completed',
        '* OK [UIDVALIDITY 1]', '* OK [UIDNEXT 1]', 'TAG2 OK SELECT completed',
        '* OK [UIDVALIDITY 1]', '* OK [UIDNEXT 4]', 'TAG3 OK SELECT completed',
        'TAG4 OK NOOP completed',
        '* SEARCH 3 1 2', 'TAG5 OK SEARCH completed',
        '* 3 FETCH (UID 3 FLAGS ())', '* 1 FETCH (UID 1 FLAGS ())', '* 2 FETCH (UID 2 FLAGS ())', 'TAG6 OK FETCH completed',
        "* OK [UIDVALIDITY {$validity}]", "* OK [UIDNEXT {$uidNext}]", 'TAG7 OK SELECT completed',
        'TAG8 OK NOOP completed',
        '* SEARCH 1 3 4', 'TAG9 OK SEARCH completed',
        '* 1 FETCH (UID 1 FLAGS ())', '* 3 FETCH (UID 3 FLAGS ())', '* 4 FETCH (UID 4 FLAGS ())', 'TAG10 OK FETCH completed',
        '* BYE Logging out', 'TAG11 OK LOGOUT completed',
    ]);
    $mailbox = new ScriptedMailbox($connection);
    $folder = new Folder($mailbox, 'INBOX');
    $received = [];

    (new Poll($folder, 1))->start(function (MessageInterface $message) use (&$received) {
        $received[] = $message->uid();

        return $message->uid() !== 4;
    });

    expect($received)->toBe([1, 2, 3, ...$expected]);
    $start = $validity === 1 ? 4 : $uidNext;
    $connection->stream()->assertWritten("TAG9 UID SEARCH UID {$start}:*");
    expect($connection->stream()->opened())->toBeFalse();
})->with([
    'same validity excludes delivered and older UIDs' => [1, 5, [4]],
    'changed validity starts a new baseline' => [2, 3, [3, 4]],
]);
