<?php

use DirectoryTree\Imap\Connection\ImapConnection;
use DirectoryTree\Imap\Connection\Responses\UntaggedResponse;
use DirectoryTree\Imap\Connection\Streams\FakeStream;
use DirectoryTree\Imap\Connection\Tokens\Atom;
use DirectoryTree\Imap\Connection\Tokens\Number;
use DirectoryTree\Imap\Exceptions\ImapCommandException;
use DirectoryTree\Imap\Exceptions\ImapConnectionClosedException;
use DirectoryTree\Imap\Exceptions\ImapConnectionTimedOutException;
use DirectoryTree\Imap\SelectionResult;
use DirectoryTree\ImapEngine\Idle;
use DirectoryTree\ImapEngine\Idle\Events\FolderSelected;
use DirectoryTree\ImapEngine\Idle\Events\MessagesExist;
use DirectoryTree\ImapEngine\MessageInterface;
use Tests\Support\ScriptedFolder;
use Tests\Support\ScriptedMailbox;

test('idle tracks arrivals across count notifications', function (?int $uidNext, int $notifications, array $responses, array $expected) {
    $connection = ImapConnection::fake(['* OK [CAPABILITY IMAP4rev1] Welcome', 'TAG1 OK LOGIN completed', ...$responses]);
    $mailbox = new ScriptedMailbox;
    $mailbox->connect($connection);
    $folder = new ScriptedFolder($mailbox, 'INBOX', [
        new FolderSelected('INBOX', new SelectionResult(uidValidity: 1, uidNext: $uidNext)),
        ...array_fill(0, $notifications, new MessagesExist('INBOX', new UntaggedResponse([
            new Atom('*'), new Number('3'), new Atom('EXISTS'),
        ]))),
    ]);
    $received = [];

    $folder->idle(function (MessageInterface $message) use (&$received) {
        $received[] = $message->uid();
    });

    expect($received)->toBe($expected);
    $connection->stream()->assertNotWritten('BODY[');
    $connection->disconnect();
})->with([
    'multiple arrivals and duplicate count notification' => [7, 2, [
        '* OK [UIDVALIDITY 1]', 'TAG2 OK SELECT completed',
        'TAG3 OK NOOP completed',
        '* SEARCH 7 9', 'TAG4 OK SEARCH completed',
        '* 3 FETCH (UID 9 FLAGS ())', '* 2 FETCH (UID 7 FLAGS ())', 'TAG5 OK FETCH completed',
        '* OK [UIDVALIDITY 1]', 'TAG6 OK SELECT completed',
        'TAG7 OK NOOP completed',
        '* SEARCH 9', 'TAG8 OK SEARCH completed',
        '* 3 FETCH (UID 9 FLAGS ())', 'TAG9 OK FETCH completed',
    ], [7, 9]],
    'message removed before fetch' => [7, 1, [
        '* OK [UIDVALIDITY 1]', 'TAG2 OK SELECT completed',
        'TAG3 OK NOOP completed',
        '* SEARCH 7', 'TAG4 OK SEARCH completed', 'TAG5 OK FETCH completed',
    ], []],
    'application connection has different uid validity' => [7, 1, [
        '* OK [UIDVALIDITY 2]', 'TAG2 OK SELECT completed',
    ], []],
    'missing uidnext snapshots existing messages' => [null, 1, [
        '* OK [UIDVALIDITY 1]', 'TAG2 OK SELECT completed',
        '* SEARCH 2 6', 'TAG3 OK SEARCH completed',
        '* OK [UIDVALIDITY 1]', 'TAG4 OK SELECT completed',
        'TAG5 OK NOOP completed',
        '* SEARCH 7', 'TAG6 OK SEARCH completed',
        '* 3 FETCH (UID 7 FLAGS ())', 'TAG7 OK FETCH completed',
    ], [7]],
    'initially empty folder delivers its first arrival' => [1, 1, [
        '* OK [UIDVALIDITY 1]', 'TAG2 OK SELECT completed',
        'TAG3 OK NOOP completed',
        '* SEARCH 1', 'TAG4 OK SEARCH completed',
        '* 1 FETCH (UID 1 FLAGS ())', 'TAG5 OK FETCH completed',
    ], [1]],
]);

test('idle retries the initial UID lookup when the server omits UIDNEXT', function (): void {
    $first = (new FakeStream)->disconnectWhenEmpty()->feed([
        '* PREAUTH [CAPABILITY IMAP4rev1] Ready',
        '* OK [UIDVALIDITY 1]', 'TAG1 OK SELECT completed',
    ]);
    $second = ImapConnection::fake([
        '* PREAUTH [CAPABILITY IMAP4rev1] Ready',
        '* OK [UIDVALIDITY 1]', 'TAG1 OK SELECT completed',
        '* SEARCH 2 6', 'TAG2 OK SEARCH completed',
        '* OK [UIDVALIDITY 1]', '* OK [UIDNEXT 8]', 'TAG3 OK SELECT completed',
        'TAG4 OK NOOP completed',
        '* SEARCH 7', 'TAG5 OK SEARCH completed',
        '* 3 FETCH (UID 7 FLAGS ())', 'TAG6 OK FETCH completed',
    ]);
    $mailbox = new ScriptedMailbox(new ImapConnection($first), $second);
    $folder = new ScriptedFolder($mailbox, 'INBOX', [
        new FolderSelected('INBOX', new SelectionResult(uidValidity: 1)),
        new MessagesExist('INBOX', new UntaggedResponse([
            new Atom('*'), new Number('3'), new Atom('EXISTS'),
        ])),
    ]);
    $received = [];

    $folder->idle(function (MessageInterface $message) use (&$received): void {
        $received[] = $message->uid();
    });

    $first->assertWritten('TAG2 UID SEARCH ALL');
    $second->stream()->assertWritten('TAG2 UID SEARCH ALL');
    $second->stream()->assertWritten('TAG5 UID SEARCH UID 7:*');
    expect($received)->toBe([7]);
    $second->disconnect();
});

test('idle reconciles a reconnect selection before waiting for another notification', function (int $validity, array $expected) {
    $connection = ImapConnection::fake([
        '* OK [CAPABILITY IMAP4rev1] Welcome', 'TAG1 OK LOGIN completed',
        '* OK [UIDVALIDITY 1]', 'TAG2 OK SELECT completed',
        'TAG3 OK NOOP completed',
        '* SEARCH 7', 'TAG4 OK SEARCH completed',
        '* 1 FETCH (UID 7 FLAGS ())', 'TAG5 OK FETCH completed',
    ]);
    $mailbox = new ScriptedMailbox;
    $mailbox->connect($connection);
    $folder = new ScriptedFolder($mailbox, 'INBOX', [
        new FolderSelected('INBOX', new SelectionResult(uidValidity: 1, uidNext: 7)),
        new FolderSelected('INBOX', new SelectionResult(uidValidity: $validity, uidNext: 8)),
        ...($validity === 1 ? [new MessagesExist('INBOX', new UntaggedResponse([
            new Atom('*'), new Number('1'), new Atom('EXISTS'),
        ]))] : []),
    ]);
    $received = [];

    $folder->idle(function (MessageInterface $message) use (&$received) {
        $received[] = $message->uid();

        return false;
    });

    expect($received)->toBe($expected);
    $connection->disconnect();
})->with([
    'unchanged validity delivers pending arrivals and honors stop' => [1, [7]],
    'changed validity starts a new arrival baseline' => [2, []],
]);

test('idle retries a lost application connection and respects uid validity', function (array $beforeDisconnect, int $validity, array $expected) {
    $stream = (new FakeStream)->disconnectWhenEmpty();
    $stream->feed(['* OK [CAPABILITY IMAP4rev1] Welcome', 'TAG1 OK LOGIN completed', ...$beforeDisconnect]);
    $first = new ImapConnection($stream);
    $second = ImapConnection::fake([
        '* OK [CAPABILITY IMAP4rev1] Welcome', 'TAG1 OK LOGIN completed',
        '* OK [UIDVALIDITY '.$validity.']', 'TAG2 OK SELECT completed',
        'TAG3 OK NOOP completed',
        '* SEARCH 7', 'TAG4 OK SEARCH completed',
        '* 1 FETCH (UID 7 FLAGS ())', 'TAG5 OK FETCH completed',
    ]);
    $mailbox = new ScriptedMailbox($first, $second);
    $mailbox->connect();
    $folder = new ScriptedFolder($mailbox, 'INBOX', [
        new FolderSelected('INBOX', new SelectionResult(uidValidity: 1, uidNext: 7)),
        new MessagesExist('INBOX', new UntaggedResponse([
            new Atom('*'), new Number('1'), new Atom('EXISTS'),
        ])),
    ]);
    $received = [];

    $folder->idle(function (MessageInterface $message) use (&$received) {
        $received[] = $message->uid();
    });

    expect($received)->toBe($expected);
    expect($mailbox->connection())->toBe($second);
    $second->disconnect();
})->with([
    'lost during select' => [[], 1, [7]],
    'lost during search' => [['* OK [UIDVALIDITY 1]', 'TAG2 OK SELECT completed', 'TAG3 OK NOOP completed'], 1, [7]],
    'lost during fetch' => [['* OK [UIDVALIDITY 1]', 'TAG2 OK SELECT completed', 'TAG3 OK NOOP completed', '* SEARCH 7', 'TAG4 OK SEARCH completed'], 1, [7]],
    'changed uid validity' => [[], 2, []],
]);

test('idle resumes the pending arrival when the first reconnect fails', function (): void {
    $first = (new FakeStream)->disconnectWhenEmpty()->feed([
        '* PREAUTH [CAPABILITY IMAP4rev1] Ready',
    ]);
    $failed = (new FakeStream)->disconnectWhenEmpty();
    $recovered = ImapConnection::fake([
        '* PREAUTH [CAPABILITY IMAP4rev1] Ready',
        '* OK [UIDVALIDITY 1]', '* OK [UIDNEXT 8]', 'TAG1 OK SELECT completed',
        'TAG2 OK NOOP completed',
        '* SEARCH 7', 'TAG3 OK SEARCH completed',
        '* 1 FETCH (UID 7 FLAGS ())', 'TAG4 OK FETCH completed',
    ]);
    $mailbox = new ScriptedMailbox(new ImapConnection($first), new ImapConnection($failed), $recovered);
    $folder = new ScriptedFolder($mailbox, 'INBOX', [
        new FolderSelected('INBOX', new SelectionResult(uidValidity: 1, uidNext: 7)),
        new MessagesExist('INBOX', new UntaggedResponse([
            new Atom('*'), new Number('1'), new Atom('EXISTS'),
        ])),
    ]);
    $received = [];

    $folder->idle(function (MessageInterface $message) use (&$received): void {
        $received[] = $message->uid();
    });

    expect($received)->toBe([7]);
    $recovered->stream()->assertWritten('TAG3 UID SEARCH UID 7:*');
    $recovered->disconnect();
});

test('idle propagates the last connection failure when both reconnect attempts fail', function (): void {
    $mailbox = new ScriptedMailbox(
        new ImapConnection((new FakeStream)->disconnectWhenEmpty()->feed('* PREAUTH [CAPABILITY IMAP4rev1] Ready')),
        ImapConnection::fake(['* BYE Restarting']),
        new ImapConnection((new FakeStream)->timeoutWhenEmpty()),
    );
    $folder = new ScriptedFolder($mailbox, 'INBOX', [
        new FolderSelected('INBOX', new SelectionResult(uidValidity: 1)),
    ]);

    $folder->idle(fn (MessageInterface $message): bool => false);
})->throws(ImapConnectionTimedOutException::class);

test('idle does not retry rejected credentials when reconnecting', function (): void {
    $mailbox = new ScriptedMailbox(
        new ImapConnection((new FakeStream)->disconnectWhenEmpty()->feed('* PREAUTH [CAPABILITY IMAP4rev1] Ready')),
        ImapConnection::fake(['* OK [CAPABILITY IMAP4rev1] Ready', 'TAG1 NO Invalid credentials']),
    );
    $folder = new ScriptedFolder($mailbox, 'INBOX', [
        new FolderSelected('INBOX', new SelectionResult(uidValidity: 1)),
    ]);

    $folder->idle(fn (MessageInterface $message): bool => false);
})->throws(ImapCommandException::class);

test('idle retries a failed delivery but resumes after a callback returns false', function (): void {
    $connection = ImapConnection::fake([
        '* PREAUTH [CAPABILITY IMAP4rev1] Ready',
        '* OK [UIDVALIDITY 1]', 'TAG1 OK SELECT completed',
        'TAG2 OK NOOP completed',
        '* SEARCH 7', 'TAG3 OK SEARCH completed',
        '* 1 FETCH (UID 7 FLAGS ())', 'TAG4 OK FETCH completed',
        '* OK [UIDVALIDITY 1]', 'TAG5 OK SELECT completed',
        'TAG6 OK NOOP completed',
        '* SEARCH 7', 'TAG7 OK SEARCH completed',
        '* 1 FETCH (UID 7 FLAGS ())', 'TAG8 OK FETCH completed',
        '* OK [UIDVALIDITY 1]', 'TAG9 OK SELECT completed',
        'TAG10 OK NOOP completed',
        '* SEARCH 8', 'TAG11 OK SEARCH completed',
        '* 2 FETCH (UID 8 FLAGS ())', 'TAG12 OK FETCH completed',
    ]);
    $folder = new ScriptedFolder(new ScriptedMailbox($connection), 'INBOX', [
        new FolderSelected('INBOX', new SelectionResult(uidValidity: 1, uidNext: 7)),
        new MessagesExist('INBOX', new UntaggedResponse([
            new Atom('*'), new Number('1'), new Atom('EXISTS'),
        ])),
    ]);
    $idle = new Idle($folder);
    $received = [];
    $callback = function (MessageInterface $message) use (&$received): bool {
        $received[] = $message->uid();

        if (count($received) === 1) {
            throw new RuntimeException('Delivery failed');
        }

        return false;
    };

    expect(fn () => $idle->await($callback))->toThrow(RuntimeException::class, 'Delivery failed');
    $idle->await($callback);
    $idle->await($callback);

    $connection->stream()->assertWritten('TAG7 UID SEARCH UID 7:*');
    $connection->stream()->assertWritten('TAG11 UID SEARCH UID 8:*');
    expect($received)->toBe([7, 7, 8]);
    $connection->disconnect();
});

test('idle propagates callback connection exceptions without reconnecting', function () {
    $connection = ImapConnection::fake([
        '* OK [CAPABILITY IMAP4rev1] Welcome', 'TAG1 OK LOGIN completed',
        '* OK [UIDVALIDITY 1]', 'TAG2 OK SELECT completed',
        'TAG3 OK NOOP completed',
        '* SEARCH 7', 'TAG4 OK SEARCH completed',
        '* 1 FETCH (UID 7 FLAGS ())', 'TAG5 OK FETCH completed',
    ]);
    $mailbox = new ScriptedMailbox;
    $mailbox->connect($connection);
    $folder = new ScriptedFolder($mailbox, 'INBOX', [
        new FolderSelected('INBOX', new SelectionResult(uidValidity: 1, uidNext: 7)),
        new MessagesExist('INBOX', new UntaggedResponse([
            new Atom('*'), new Number('1'), new Atom('EXISTS'),
        ])),
    ]);
    $exception = new ImapConnectionClosedException('Application callback failed');

    expect(fn () => $folder->idle(function () use ($exception) {
        throw $exception;
    }))->toThrow($exception);
    expect($mailbox->connection())->toBe($connection);
    $connection->stream()->assertNotWritten('LOGOUT');
    $connection->disconnect();
});
