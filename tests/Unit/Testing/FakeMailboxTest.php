<?php

use DirectoryTree\Imap\Exceptions\ImapCapabilityException;
use DirectoryTree\Imap\Selection\CondStore;
use DirectoryTree\Imap\Selection\QuickResync;
use DirectoryTree\ImapEngine\Mailbox;
use DirectoryTree\ImapEngine\Testing\FakeFolder;
use DirectoryTree\ImapEngine\Testing\FakeFolderRepository;
use DirectoryTree\ImapEngine\Testing\FakeMailbox;

test('it can be created with basic properties', function () {
    $mailbox = FakeMailbox::make(
        ['host' => 'imap.example.com', 'username' => 'user1'],
        [new FakeFolder('inbox')],
        ['IMAP4rev1', 'STARTTLS']
    );

    expect($mailbox)->toBeInstanceOf(FakeMailbox::class);
    expect($mailbox->config('host'))->toBe('imap.example.com');
    expect($mailbox->config('username'))->toBe('user1');
    expect($mailbox->capabilities()->advertised())->toBe(['IMAP4REV1', 'STARTTLS']);
    expect($mailbox->capabilities()->isSupported('imap4rev1'))->toBeTrue();
    expect($mailbox->capabilities()->isSupported('START'))->toBeFalse();
});

test('equivalent mailbox configurations produce the same fingerprint', function () {
    expect(FakeMailbox::make()->fingerprint())->toBe(Mailbox::make()->fingerprint());

    $mailbox = Mailbox::make(['host' => 'imap.example.com', 'port' => 993, 'username' => '123']);
    $fake = FakeMailbox::make(['host' => 'imap.example.com', 'port' => '993', 'username' => 123]);

    expect($fake->fingerprint())->toBe($mailbox->fingerprint());
});

test('it returns config values correctly', function () {
    $mailbox = FakeMailbox::make([
        'host' => 'imap.example.com',
        'port' => 993,
        'encryption' => 'ssl',
    ]);

    expect($mailbox->config('host'))->toBe('imap.example.com');
    expect($mailbox->config('port'))->toBe(993);
    expect($mailbox->config('encryption'))->toBe('ssl');
    expect($mailbox->config('unknown', 'default'))->toBe('default');
    expect($mailbox->config())->toBe([
        'host' => 'imap.example.com',
        'port' => 993,
        'encryption' => 'ssl',
    ]);
});

test('it reconnects while updating only the password', function (?string $password, string $expectedPassword) {
    $folder = new FakeFolder('inbox');
    $config = ['host' => 'imap.example.com', 'username' => 'foo', 'password' => 'old-password'];
    $mailbox = FakeMailbox::make($config, [$folder]);
    $mailbox->select($folder);

    $mailbox->reconnect(password: $password);

    expect($mailbox->config())->toBe([...$config, 'password' => $expectedPassword]);
    expect($mailbox->selected($folder))->toBeFalse();
    expect($folder->mailbox())->toBe($mailbox);
    expect($mailbox->inbox())->toBe($folder);

    $mailbox->reconnect();

    expect($mailbox->config('password'))->toBe($expectedPassword);
})->with([
    'unchanged password' => [null, 'old-password'],
    'replacement password' => ['new-password', 'new-password'],
    'empty password' => ['', ''],
]);

test('it is always connected', function () {
    $mailbox = FakeMailbox::make();

    expect($mailbox->connected())->toBeTrue();
});

test('it tracks enabled capabilities until reconnection', function () {
    $mailbox = FakeMailbox::make(capabilities: ['QRESYNC']);
    $capabilities = $mailbox->capabilities();

    expect($mailbox->capabilities()->isEnabled('QRESYNC'))->toBeFalse();

    $mailbox->enable('qresync');

    expect($mailbox->capabilities()->isEnabled('QRESYNC'))->toBeTrue();
    expect($capabilities->isEnabled('QRESYNC'))->toBeFalse();

    $mailbox->reconnect();

    expect($mailbox->capabilities()->isEnabled('QRESYNC'))->toBeFalse();
    expect($mailbox->capabilities()->isSupported('QRESYNC'))->toBeTrue();
});

test('it resets connection state when disconnected', function () {
    $folder = new FakeFolder('inbox');
    $mailbox = FakeMailbox::make(folders: [$folder], capabilities: ['QRESYNC']);

    $mailbox->enable('QRESYNC');
    $mailbox->select($folder);
    $mailbox->disconnect();

    expect($mailbox->selected($folder))->toBeFalse()
        ->and($mailbox->capabilities()->isSupported('QRESYNC'))->toBeTrue()
        ->and($mailbox->capabilities()->isEnabled('QRESYNC'))->toBeFalse();
});

test('it resets connection state when cloned', function () {
    $folder = new FakeFolder('inbox');
    $mailbox = FakeMailbox::make(folders: [$folder], capabilities: ['QRESYNC']);

    $mailbox->enable('QRESYNC');
    $mailbox->select($folder);

    $clone = clone $mailbox;

    expect($clone->selected($folder))->toBeFalse()
        ->and($clone->capabilities()->isSupported('QRESYNC'))->toBeTrue()
        ->and($clone->capabilities()->isEnabled('QRESYNC'))->toBeFalse()
        ->and($mailbox->selected($folder))->toBeTrue()
        ->and($mailbox->capabilities()->isEnabled('QRESYNC'))->toBeTrue();
});

test('it rejects enabling unsupported capabilities without enabling the rest', function (): void {
    $mailbox = FakeMailbox::make(capabilities: ['QRESYNC']);

    expect(fn () => $mailbox->enable('qresync', 'condstore'))->toThrow(
        ImapCapabilityException::class,
        'Unable to enable capability [CONDSTORE]. The IMAP server did not advertise it.',
    );
    expect($mailbox->capabilities()->isEnabled('QRESYNC'))->toBeFalse();
});

test('it requires an exact advertised capability to enable', function () {
    $mailbox = FakeMailbox::make(capabilities: ['AUTH=XOAUTH2']);

    expect($mailbox->capabilities()->isSupported('AUTH'))->toBeTrue();
    expect(fn () => $mailbox->enable('AUTH'))->toThrow(
        ImapCapabilityException::class,
        'Unable to enable capability [AUTH]. The IMAP server did not advertise it.',
    );
});

test('it returns folder repository', function () {
    $mailbox = FakeMailbox::make();

    expect($mailbox->folders())->toBeInstanceOf(FakeFolderRepository::class);
});

test('it can access inbox folder', function () {
    $inbox = new FakeFolder('inbox');
    $mailbox = FakeMailbox::make(folders: [$inbox]);

    expect($mailbox->inbox())->toBe($inbox);
});

test('it can select and check selected folders', function () {
    $folder = new FakeFolder('inbox');
    $mailbox = FakeMailbox::make(folders: [$folder]);

    expect($mailbox->selected($folder))->toBeFalse();

    $mailbox->select($folder);

    expect($mailbox->selected($folder))->toBeTrue();
});

test('it rejects selection options for unsupported capabilities', function () {
    $folder = new FakeFolder('inbox');
    $mailbox = FakeMailbox::make(folders: [$folder]);

    expect(fn () => $mailbox->select($folder, options: new CondStore))->toThrow(
        ImapCapabilityException::class,
        'The IMAP server does not support the [CONDSTORE] capability.',
    );

    expect(fn () => $folder->examine(new CondStore))->toThrow(ImapCapabilityException::class);
    expect($mailbox->selected($folder))->toBeFalse();
});

test('it enables selection options that require enablement', function () {
    $folder = new FakeFolder('inbox');
    $mailbox = FakeMailbox::make(folders: [$folder], capabilities: ['QRESYNC']);

    $mailbox->select($folder, options: new QuickResync(777, 42));

    expect($mailbox->capabilities()->isEnabled('QRESYNC'))->toBeTrue();
    expect($mailbox->selected($folder))->toBeTrue();
});

test('uidonly allows qresync without sequence match data', function () {
    $folder = new FakeFolder('INBOX');
    $mailbox = FakeMailbox::make(folders: [$folder], capabilities: ['UIDONLY', 'QRESYNC']);
    $mailbox->enable('UIDONLY');

    $folder->select(true, new QuickResync(1, 42, [7]));

    expect($mailbox->selected($folder))->toBeTrue();
    expect(fn () => $folder->examine(new QuickResync(1, 42, [7], [[1], [7]])))
        ->toThrow(InvalidArgumentException::class, 'Message sequence numbers cannot be used after enabling UIDONLY.');
});

test('it cannot enable selection options after selecting a folder', function () {
    $inbox = new FakeFolder('inbox');
    $archive = new FakeFolder('archive');
    $mailbox = FakeMailbox::make(folders: [$inbox, $archive], capabilities: ['QRESYNC']);

    $mailbox->select($inbox);

    expect(fn () => $mailbox->select($archive, options: new QuickResync(777, 42)))->toThrow(
        ImapCapabilityException::class,
        'Unable to enable capabilities while a folder is selected or examined. Reconnect before enabling them.',
    );

    expect($mailbox->capabilities()->isEnabled('QRESYNC'))->toBeFalse();
    expect($mailbox->selected($inbox))->toBeTrue();
    expect($mailbox->selected($archive))->toBeFalse();
});

test('it cannot enable selection options after examining a folder', function () {
    $inbox = new FakeFolder('inbox');
    $archive = new FakeFolder('archive');
    $mailbox = FakeMailbox::make(folders: [$inbox, $archive], capabilities: ['QRESYNC']);

    $mailbox->examine($inbox);

    expect($mailbox->selected($inbox))->toBeFalse();
    expect(fn () => $mailbox->select($archive, options: new QuickResync(777, 42)))->toThrow(
        ImapCapabilityException::class,
        'Unable to enable capabilities while a folder is selected or examined. Reconnect before enabling them.',
    );

    expect($mailbox->capabilities()->isEnabled('QRESYNC'))->toBeFalse();
    expect($mailbox->selected($archive))->toBeFalse();
});

test('cloned folders belong to and select the cloned mailbox', function () {
    $mailbox = FakeMailbox::make(folders: [new FakeFolder('inbox')], capabilities: ['QRESYNC']);
    $clone = clone $mailbox;

    $clone->inbox()->select();

    expect($clone->inbox())->not->toBe($mailbox->inbox())
        ->and($clone->inbox()->mailbox())->toBe($clone)
        ->and($mailbox->inbox()->mailbox())->toBe($mailbox)
        ->and($clone->selected($clone->inbox()))->toBeTrue()
        ->and($mailbox->selected($mailbox->inbox()))->toBeFalse();

    $mailbox->enable('QRESYNC');

    expect($clone->capabilities()->isEnabled('QRESYNC'))->toBeFalse();
});

test('fake examine validates and enables selection options', function () {
    $mailbox = FakeMailbox::make([], [new FakeFolder('INBOX')], ['IMAP4rev1', 'ENABLE', 'QRESYNC']);
    $folder = $mailbox->folders()->find('INBOX');

    expect($folder->examine(new QuickResync(1, 42))->changes()->messages())->toBeEmpty();
    expect($mailbox->capabilities()->isEnabled('QRESYNC'))->toBeTrue();
    expect($mailbox->selected($folder))->toBeFalse();
    expect($folder->examine(new CondStore)->changes()->messages())->toBeEmpty();
    expect($folder->expunge()->sequenceNumbers())->toBeEmpty();
    expect($folder->expunge()->vanishedUids()->all())->toBe([]);
});
