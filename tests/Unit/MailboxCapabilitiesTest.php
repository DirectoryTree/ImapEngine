<?php

use DirectoryTree\Imap\Connection\ImapConnection;
use DirectoryTree\Imap\Connection\Streams\FakeStream;
use DirectoryTree\Imap\Exceptions\ImapCapabilityException;
use DirectoryTree\Imap\Exceptions\ImapCommandException;
use DirectoryTree\Imap\Selection\CondStore;
use DirectoryTree\Imap\Selection\QuickResync;
use DirectoryTree\ImapEngine\Folder;
use DirectoryTree\ImapEngine\Mailbox;

test('the mailbox follows the capabilities reported during and after login', function () {
    $connection = ImapConnection::fake([
        '* OK Ready',
        '* CAPABILITY IMAP4rev1 AUTH=PLAIN', 'TAG1 OK CAPABILITY completed',
        'TAG2 OK [CAPABILITY IMAP4rev1 IDLE] Logged in',
        '* OK [CAPABILITY IMAP4rev1 MOVE] Updated', 'TAG3 OK NOOP completed',
    ]);
    $mailbox = Mailbox::make();
    $mailbox->connect($connection);

    expect($mailbox->capabilities()->advertised())->toBe(['IMAP4REV1', 'IDLE']);

    $connection->noop();

    expect($mailbox->capabilities()->advertised())->toBe(['IMAP4REV1', 'MOVE']);
    $connection->stream()->assertWritten('TAG1 CAPABILITY');
    $connection->stream()->assertWritten('TAG2 LOGIN');
    $connection->stream()->assertWritten('TAG3 NOOP');
    $connection->stream()->assertNotWritten('CAPABILITY');
});

test('disconnect clears capabilities and enabled extensions for the next connection', function () {
    $mailbox = Mailbox::make();
    $mailbox->connect(ImapConnection::fake([
        '* OK [CAPABILITY IMAP4rev1] Ready',
        'TAG1 OK Logged in',
        '* CAPABILITY IMAP4rev1 ENABLE QRESYNC',
        'TAG2 OK CAPABILITY completed',
        '* ENABLED QRESYNC',
        'TAG3 OK ENABLE completed',
        'TAG4 OK SELECT completed',
        'TAG5 OK LOGOUT completed',
    ]));

    $capabilities = $mailbox->capabilities();

    $mailbox->enable('qresync');
    $folder = new Folder($mailbox, 'INBOX');
    $folder->select();

    expect($mailbox->capabilities()->isEnabled('qresync'))->toBeTrue();
    expect($capabilities->isEnabled('qresync'))->toBeFalse();
    expect($mailbox->capabilities()->isSupported('QRESYNC'))->toBeTrue();

    $mailbox->disconnect();

    expect($mailbox->selected($folder))->toBeFalse();

    $stream = new FakeStream;
    $stream->feed([
        '* OK [CAPABILITY IMAP4rev1] Ready',
        'TAG1 OK Logged in',
        '* CAPABILITY IMAP4rev1 CONDSTORE',
        'TAG2 OK CAPABILITY completed',
    ]);
    $mailbox->connect(new ImapConnection($stream));

    expect($mailbox->capabilities()->isEnabled('QRESYNC'))->toBeFalse();
    expect($mailbox->capabilities()->isSupported('QRESYNC'))->toBeFalse();
    expect($mailbox->capabilities()->isSupported('CONDSTORE'))->toBeTrue();
    $stream->assertWritten('TAG2 CAPABILITY');
});

test('clones discover their own capabilities without changing the original mailbox', function () {
    $mailbox = Mailbox::make();
    $mailbox->connect(ImapConnection::fake([
        '* OK [CAPABILITY IMAP4rev1] Ready',
        'TAG1 OK Logged in',
        '* CAPABILITY IMAP4rev1 ENABLE QRESYNC',
        'TAG2 OK CAPABILITY completed',
        '* ENABLED QRESYNC',
        'TAG3 OK ENABLE completed',
    ]));
    $mailbox->enable('QRESYNC');

    $clone = clone $mailbox;

    expect($mailbox->capabilities()->isEnabled('QRESYNC'))->toBeTrue();

    $stream = new FakeStream;
    $stream->feed([
        '* OK [CAPABILITY IMAP4rev1] Ready',
        'TAG1 OK Logged in',
        '* CAPABILITY IMAP4rev1 CONDSTORE',
        'TAG2 OK CAPABILITY completed',
    ]);
    $clone->connect(new ImapConnection($stream));

    expect($clone->capabilities()->isEnabled('QRESYNC'))->toBeFalse();
    expect($clone->capabilities()->isSupported('QRESYNC'))->toBeFalse();
    expect($clone->capabilities()->isSupported('CONDSTORE'))->toBeTrue();
    expect($mailbox->capabilities()->isSupported('QRESYNC'))->toBeTrue();
    $stream->assertWritten('TAG2 CAPABILITY');
});

test('dual-version servers only imply rev2 capabilities after enabling rev2', function () {
    $mailbox = Mailbox::make();
    $mailbox->connect(ImapConnection::fake([
        '* OK [CAPABILITY IMAP4rev1] Ready',
        'TAG1 OK Logged in',
        '* CAPABILITY IMAP4rev1 IMAP4rev2 ENABLE MOVE',
        'TAG2 OK CAPABILITY completed',
        '* ENABLED IMAP4rev2',
        'TAG3 OK ENABLE completed',
    ]));

    expect($mailbox->capabilities()->isSupported('MOVE'))->toBeTrue();
    expect($mailbox->capabilities()->isSupported('IDLE'))->toBeFalse();

    $mailbox->enable('IMAP4rev2');

    expect($mailbox->capabilities()->isSupported('IDLE'))->toBeTrue();
    expect($mailbox->capabilities()->isAdvertised('IDLE'))->toBeFalse();
    expect($mailbox->capabilities()->isEnabled('IDLE'))->toBeFalse();
});

test('enable retries only capabilities the server did not acknowledge', function (): void {
    $connection = ImapConnection::fake([
        '* OK [CAPABILITY IMAP4rev1] Ready', 'TAG1 OK Logged in',
        '* CAPABILITY IMAP4rev1 ENABLE QRESYNC UTF8=ACCEPT', 'TAG2 OK CAPABILITY completed',
        '* ENABLED QRESYNC', 'TAG3 OK ENABLE completed',
        '* ENABLED UTF8=ACCEPT', 'TAG4 OK ENABLE completed',
    ]);
    $mailbox = Mailbox::make();
    $mailbox->connect($connection);

    $mailbox->enable('qresync', 'QRESYNC', 'utf8=accept');

    $connection->stream()->assertWritten("TAG3 ENABLE QRESYNC UTF8=ACCEPT\r\n");
    expect($mailbox->capabilities()->isEnabled('QRESYNC'))->toBeTrue();
    expect($mailbox->capabilities()->isEnabled('UTF8=ACCEPT'))->toBeFalse();

    $mailbox->enable('QRESYNC', 'UTF8=ACCEPT');

    $connection->stream()->assertWritten("TAG4 ENABLE UTF8=ACCEPT\r\n");
    expect($mailbox->capabilities()->isEnabled('UTF8=ACCEPT'))->toBeTrue();
    $connection->disconnect();
});

test('enable requires an exact advertised capability', function () {
    $stream = new FakeStream;
    $stream->feed([
        '* OK [CAPABILITY IMAP4rev1] Ready',
        'TAG1 OK Logged in',
        '* CAPABILITY IMAP4rev1 ENABLE AUTH=XOAUTH2',
        'TAG2 OK CAPABILITY completed',
    ]);

    $mailbox = Mailbox::make();
    $mailbox->connect(new ImapConnection($stream));

    expect($mailbox->capabilities()->isSupported('AUTH'))->toBeTrue();
    expect(fn () => $mailbox->enable('AUTH'))->toThrow(
        ImapCapabilityException::class,
        'Unable to enable capability [AUTH]. The IMAP server did not advertise it.',
    );

    $stream->assertNotWritten('ENABLE AUTH');
});

test('a failed folder change clears the selection without allowing enable again', function (string $method) {
    $connection = ImapConnection::fake([
        '* PREAUTH [CAPABILITY IMAP4rev1 ENABLE QRESYNC] Ready',
        'TAG1 OK SELECT completed',
        'TAG2 NO Mailbox unavailable',
    ]);
    $mailbox = Mailbox::make();
    $mailbox->connect($connection);
    $inbox = $mailbox->inbox();
    $missing = new Folder($mailbox, 'Missing');

    $inbox->select();

    expect(fn () => $missing->{$method}())->toThrow(ImapCommandException::class);
    expect($mailbox->selected($inbox))->toBeFalse();
    expect(fn () => $mailbox->enable('QRESYNC'))->toThrow(
        LogicException::class,
        'Cannot issue ENABLE in the deselected state.'
    );

    expect($mailbox->capabilities()->isEnabled('QRESYNC'))->toBeFalse();
    $connection->stream()->assertNotWritten('ENABLE QRESYNC');
})->with(['select', 'examine']);

test('examine forwards selection options and enables qresync before selection', function (bool $qresync) {
    $option = $qresync ? new QuickResync(1, 42) : new CondStore;
    $tag = $qresync ? 4 : 3;
    $connection = ImapConnection::fake([
        '* OK [CAPABILITY IMAP4rev1] Welcome', 'TAG1 OK LOGIN completed',
        '* CAPABILITY IMAP4rev1 ENABLE CONDSTORE QRESYNC', 'TAG2 OK CAPABILITY completed',
        ...($qresync ? ['* ENABLED QRESYNC', 'TAG3 OK ENABLE completed'] : []),
        '* OK [HIGHESTMODSEQ 43]', "TAG{$tag} OK EXAMINE completed",
    ]);
    $mailbox = new Mailbox;
    $mailbox->connect($connection);
    $folder = new Folder($mailbox, 'INBOX');

    expect($folder->examine($option)->highestModSequence())->toBe(43);
    expect($mailbox->selected($folder))->toBeFalse();
    $connection->stream()->assertWritten('TAG'.$tag.' EXAMINE "INBOX" ('.$option->toImap().')');
    if ($qresync) {
        $connection->stream()->assertWritten('TAG3 ENABLE QRESYNC');
        expect($mailbox->capabilities()->isEnabled('QRESYNC'))->toBeTrue();
    }
    $connection->disconnect();
})->with([false, true]);

test('examine rejects unsupported options before sending the command', function () {
    $connection = ImapConnection::fake([
        '* OK [CAPABILITY IMAP4rev1] Welcome', 'TAG1 OK LOGIN completed',
        '* CAPABILITY IMAP4rev1', 'TAG2 OK CAPABILITY completed',
    ]);
    $mailbox = new Mailbox;
    $mailbox->connect($connection);

    expect(fn () => $mailbox->examine(new Folder($mailbox, 'INBOX'), new CondStore))
        ->toThrow(ImapCapabilityException::class, 'The IMAP server does not support the [CONDSTORE] capability.');
    $connection->stream()->assertNotWritten('EXAMINE');
    $connection->disconnect();
});
