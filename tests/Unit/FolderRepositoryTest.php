<?php

use DirectoryTree\Imap\Connection\ImapConnection;
use DirectoryTree\Imap\Connection\Streams\FakeStream;
use DirectoryTree\Imap\Exceptions\ImapCapabilityException;
use DirectoryTree\ImapEngine\Enums\ImapSpecialUse;
use DirectoryTree\ImapEngine\FolderData;
use DirectoryTree\ImapEngine\Mailbox;

test('folder references and patterns use modified UTF-7 until UTF-8 is enabled', function (): void {
    $connection = ImapConnection::fake([
        '* OK [CAPABILITY IMAP4rev1] Welcome', 'TAG1 OK Logged in',
        '* CAPABILITY IMAP4rev1 IMAP4rev2 ENABLE UTF8=ACCEPT', 'TAG2 OK CAPABILITY completed',
        '* LIST () "/" "R&-D/&AMk-quipe &- RH"', 'TAG3 OK LIST completed',
    ]);
    $mailbox = Mailbox::make();
    $mailbox->connect($connection);

    $folder = $mailbox->folders()->get('Équipe & RH', 'R&D/')->firstOrFail();

    expect($folder->name())->toBe('Équipe & RH')
        ->and($folder->path())->toBe('R&D/Équipe & RH');

    $connection->stream()->assertWritten('TAG3 LIST "R&-D/" "&AMk-quipe &- RH"');
});

test('rev2-only servers use UTF-8 for lookups without an explicit enable', function (): void {
    $connection = ImapConnection::fake([
        '* OK [CAPABILITY IMAP4rev1] Welcome', 'TAG1 OK Logged in',
        '* CAPABILITY IMAP4rev2', 'TAG2 OK CAPABILITY completed',
        '+ Ready for literal',
        '* LIST () "/" "Équipe"', 'TAG3 OK LIST completed',
    ]);
    $mailbox = Mailbox::make();
    $mailbox->connect($connection);

    $folder = $mailbox->folders()->findOrFail('Équipe');

    expect($folder->name())->toBe('Équipe');
    $connection->stream()->assertWritten('TAG3 LIST "" {7}');
    $connection->stream()->assertWritten('Équipe');
});

test('a wildcard listing decodes folder names using the session encoding', function (string $version, string $name, string $expected): void {
    $connection = ImapConnection::fake([
        '* OK [CAPABILITY IMAP4rev1] Welcome', 'TAG1 OK Logged in',
        '* LIST () "/" "Archive/'.$name.'"', 'TAG2 OK LIST completed',
        "* CAPABILITY {$version}", 'TAG3 OK CAPABILITY completed',
    ]);
    $mailbox = Mailbox::make();
    $mailbox->connect($connection);

    $folder = $mailbox->folders()->get()->firstOrFail();

    expect($folder->path())->toBe("Archive/{$expected}")
        ->and($folder->name())->toBe($expected);
})->with([
    'modified UTF-7' => ['IMAP4rev1', '&BBoEPgRABDcEOAQ9BDA-', 'Корзина'],
    'escaped ampersand' => ['IMAP4rev1', '&-AMk-', '&AMk-'],
    'literal ampersand' => ['IMAP4rev2', '&AMk-', '&AMk-'],
]);

test('it requests special-use attributes when supported', function () {
    $stream = new FakeStream;
    $stream->feed([
        '* OK [CAPABILITY IMAP4rev1] Welcome to IMAP',
        'TAG1 OK Logged in',
        '* CAPABILITY IMAP4rev1 LIST-EXTENDED SPECIAL-USE',
        'TAG2 OK CAPABILITY completed',
        '* LIST (\\sent \\HasNoChildren) "/" "Outgoing"',
        'TAG3 OK LIST completed',
    ]);

    $mailbox = Mailbox::make([
        'host' => 'imap.example.com',
        'username' => 'foo',
        'password' => 'bar',
    ]);

    $mailbox->connect(new ImapConnection($stream));

    $folders = $mailbox->folders()
        ->with(FolderData::SpecialUse)
        ->get();

    expect($folders->findBySpecialUse(ImapSpecialUse::Sent)?->path())->toBe('Outgoing');

    $stream->assertWritten('TAG3 LIST "" "*" RETURN (SPECIAL-USE)');
});

test('it does not infer special uses from folder names', function () {
    $stream = new FakeStream;
    $stream->feed([
        '* OK [CAPABILITY IMAP4rev1] Welcome to IMAP',
        'TAG1 OK Logged in',
        '* LIST (\\HasNoChildren) "/" "Sent Items"',
        'TAG2 OK LIST completed',
    ]);

    $mailbox = Mailbox::make([
        'host' => 'imap.example.com',
        'username' => 'foo',
        'password' => 'bar',
    ]);

    $mailbox->connect(new ImapConnection($stream));

    $folders = $mailbox->folders()->get();

    expect($folders->findBySpecialUse(ImapSpecialUse::Sent))->toBeNull();

    $stream->assertWritten('TAG2 LIST "" "*"');
    $stream->assertNotWritten('TAG2 LIST "" "*" RETURN (SPECIAL-USE)');
});

test('it resolves special-use attributes from an ordinary list response', function () {
    $stream = new FakeStream;
    $stream->feed([
        '* OK [CAPABILITY IMAP4rev1] Welcome to IMAP',
        'TAG1 OK Logged in',
        '* LIST (\\Sent \\HasNoChildren) "/" "Outgoing"',
        'TAG2 OK LIST completed',
    ]);

    $mailbox = Mailbox::make([
        'host' => 'imap.example.com',
        'username' => 'foo',
        'password' => 'bar',
    ]);

    $mailbox->connect(new ImapConnection($stream));

    $folders = $mailbox->folders()->get();

    expect($folders->findBySpecialUse(ImapSpecialUse::Sent)?->path())->toBe('Outgoing');

    $stream->assertWritten('TAG2 LIST "" "*"');
});

test('it resolves special-use attributes instead of matching folder names', function () {
    $stream = new FakeStream;
    $stream->feed([
        '* OK [CAPABILITY IMAP4rev1] Welcome to IMAP',
        'TAG1 OK Logged in',
        '* CAPABILITY IMAP4rev1 LIST-EXTENDED SPECIAL-USE',
        'TAG2 OK CAPABILITY completed',
        '* LIST (\\HasNoChildren) "/" "Sent"',
        '* LIST (\\Sent \\HasNoChildren) "/" "Outgoing"',
        'TAG3 OK LIST completed',
    ]);

    $mailbox = Mailbox::make([
        'host' => 'imap.example.com',
        'username' => 'foo',
        'password' => 'bar',
    ]);

    $mailbox->connect(new ImapConnection($stream));

    $folders = $mailbox->folders()
        ->with(FolderData::SpecialUse)
        ->get();

    expect($folders->findBySpecialUse(ImapSpecialUse::Sent)?->path())->toBe('Outgoing');
});

test('it returns null when a special-use folder cannot be resolved', function () {
    $stream = new FakeStream;
    $stream->feed([
        '* OK [CAPABILITY IMAP4rev1] Welcome to IMAP',
        'TAG1 OK Logged in',
        '* LIST (\\HasNoChildren) "/" "INBOX"',
        'TAG2 OK LIST completed',
    ]);

    $mailbox = Mailbox::make([
        'host' => 'imap.example.com',
        'username' => 'foo',
        'password' => 'bar',
    ]);

    $mailbox->connect(new ImapConnection($stream));

    $folders = $mailbox->folders()->get();

    expect($folders->findBySpecialUse(ImapSpecialUse::Archive))->toBeNull();
});

test('it throws when requested folder data is not supported', function () {
    $stream = new FakeStream;
    $stream->feed([
        '* OK [CAPABILITY IMAP4rev1] Welcome to IMAP',
        'TAG1 OK Logged in',
        '* CAPABILITY IMAP4rev1',
        'TAG2 OK CAPABILITY completed',
    ]);

    $mailbox = Mailbox::make([
        'host' => 'imap.example.com',
        'username' => 'foo',
        'password' => 'bar',
    ]);

    $mailbox->connect(new ImapConnection($stream));

    expect(fn () => $mailbox->folders()
        ->with(FolderData::SpecialUse)
        ->get()
    )->toThrow(ImapCapabilityException::class);
});

test('folder listing ignores additional untagged responses', function () {
    $stream = new FakeStream;
    $stream->feed([
        '* OK [CAPABILITY IMAP4rev1] Ready',
        'TAG1 OK Logged in',
        '* LIST () "/" "INBOX"',
        '* STATUS "INBOX" (MESSAGES 5)',
        'TAG2 OK LIST completed',
    ]);

    $mailbox = Mailbox::make();
    $mailbox->connect(new ImapConnection($stream));

    $folders = $mailbox->folders()->get();

    expect($folders)->toHaveCount(1);
    expect($folders->first()->path())->toBe('INBOX');
});
