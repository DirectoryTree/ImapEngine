<?php

use DirectoryTree\ImapEngine\Connection\ConnectionInterface;
use DirectoryTree\ImapEngine\Connection\ImapConnection;
use DirectoryTree\ImapEngine\Connection\Streams\FakeStream;
use DirectoryTree\ImapEngine\Exceptions\ImapCommandException;
use DirectoryTree\ImapEngine\Exceptions\ImapConnectionFailedException;
use DirectoryTree\ImapEngine\Folder;
use DirectoryTree\ImapEngine\FolderData;
use DirectoryTree\ImapEngine\Mailbox;
use DirectoryTree\ImapEngine\MessageQuery;

test('config defaults', function () {
    $mailbox = Mailbox::make();

    expect($mailbox->config())->toBe([
        'port' => 993,
        'host' => '',
        'timeout' => 30,
        'debug' => false,
        'username' => '',
        'password' => '',
        'encryption' => 'ssl',
        'validate_cert' => true,
        'authentication' => 'login',
        'tls' => [],
        'proxy' => [
            'socket' => null,
            'username' => null,
            'password' => null,
            'request_fulluri' => false,
        ],
    ]);
});

test('config', function () {
    $mailbox = Mailbox::make([
        'username' => 'foo',
        'password' => 'bar',
    ]);

    expect($mailbox->config())->toBe([
        'port' => 993,
        'host' => '',
        'timeout' => 30,
        'debug' => false,
        'username' => 'foo',
        'password' => 'bar',
        'encryption' => 'ssl',
        'validate_cert' => true,
        'authentication' => 'login',
        'tls' => [],
        'proxy' => [
            'socket' => null,
            'username' => null,
            'password' => null,
            'request_fulluri' => false,
        ],
    ]);
});

test('config dot notated access', function () {
    $mailbox = Mailbox::make([
        'username' => 'foo',
        'proxy' => ['username' => 'bar'],
    ]);

    expect($mailbox->config('username'))->toBe('foo');
    expect($mailbox->config('proxy.username'))->toBe('bar');
});

test('serialization', function () {
    $mailbox = Mailbox::make([
        'host' => 'imap.example.com',
        'username' => 'foo',
        'password' => 'bar',
    ]);

    $serialized = serialize($mailbox);

    expect(unserialize($serialized))
        ->toBeInstanceOf(Mailbox::class)
        ->config()->toBe($mailbox->config());
});

test('serializing a mailbox clears connection state on restore', function () {
    $mailbox = Mailbox::make(['host' => 'imap.example.com']);

    $mailbox->connect(ImapConnection::fake([
        '* OK Welcome to IMAP',
        'TAG1 OK Logged in',
        'TAG2 OK SELECT completed',
        '* CAPABILITY IMAP4rev1 IDLE',
        'TAG3 OK CAPABILITY completed',
    ]));

    $inbox = new Folder($mailbox, 'INBOX');
    $mailbox->select($inbox);

    expect($mailbox->capabilities()->all())->toBe(['IMAP4REV1', 'IDLE']);

    $restored = unserialize(serialize($mailbox));

    expect($mailbox->connected())->toBeTrue();
    expect($restored->config())->toBe($mailbox->config());
    expect($restored->connected())->toBeFalse();
    expect($restored->selected($inbox))->toBeFalse();

    $restored->connect(ImapConnection::fake([
        '* OK Welcome to IMAP',
        'TAG1 OK Logged in',
        '* CAPABILITY IMAP4rev1 UIDPLUS',
        'TAG2 OK CAPABILITY completed',
    ]));

    expect($restored->capabilities()->all())->toBe(['IMAP4REV1', 'UIDPLUS']);
});

test('connect', function () {
    $mailbox = Mailbox::make();

    $mailbox->connect(ImapConnection::fake([
        '* OK Welcome to IMAP',
        'TAG1 OK Logged in',
    ]));

    expect($mailbox->connected())->toBeTrue();
});

test('connect uses XOAUTH2 for OAuth authentication', function () {
    $stream = new FakeStream;
    $stream->feed(['* OK Welcome to IMAP', '+', 'TAG1 OK Authenticated']);

    $mailbox = Mailbox::make([
        'authentication' => 'xoauth2',
        'username' => 'foo',
        'password' => 'token',
    ]);

    $mailbox->connect(new ImapConnection($stream));

    $credentials = base64_encode("user=foo\x01auth=Bearer token\x01\x01");

    $stream->assertWritten("TAG1 AUTHENTICATE XOAUTH2\r\n");
    $stream->assertWritten("{$credentials}\r\n");
});

test('connect rejects a missing OAuth token before authentication', function () {
    $stream = new FakeStream;
    $stream->feed('* OK Welcome to IMAP');

    $mailbox = Mailbox::make(['authentication' => 'xoauth2', 'password' => null]);

    expect(fn () => $mailbox->connect(new ImapConnection($stream)))->toThrow(TypeError::class);

    $stream->assertNotWritten('AUTHENTICATE');
});

test('reconnect preserves the mailbox and its folders while updating only the password', function (?string $password, string $expectedPassword) {
    $mailbox = new class(['host' => 'imap.example.com', 'username' => 'foo', 'password' => 'old-password']) extends Mailbox
    {
        public array $connections = [];

        public function connect(?ConnectionInterface $connection = null): void
        {
            parent::connect($connection ?? array_shift($this->connections));
        }
    };

    $stream = new FakeStream;
    $stream->feed([
        '* OK Ready',
        'TAG1 OK Logged in',
        'TAG2 OK Selected',
        'TAG3 OK Logged out',
    ]);
    $connection = new ImapConnection($stream);
    $mailbox->connect($connection);
    $config = $mailbox->config();
    $folder = new Folder($mailbox, 'INBOX');
    $folder->select();

    $reconnected = new FakeStream;
    $reconnected->feed([
        '* OK Ready',
        'TAG1 OK Logged in',
        'TAG2 OK Selected',
        '* SEARCH',
        'TAG3 OK SEARCH completed',
        'TAG4 OK Logged out',
    ]);
    $subsequent = new FakeStream;
    $subsequent->feed(['* OK Ready', 'TAG1 OK Logged in']);
    $mailbox->connections = [new ImapConnection($reconnected), new ImapConnection($subsequent)];

    $mailbox->reconnect(password: $password);

    expect($connection->connected())->toBeFalse();
    expect($mailbox->connected())->toBeTrue();
    expect($mailbox->config())->toBe([...$config, 'password' => $expectedPassword]);
    expect($mailbox->selected($folder))->toBeFalse();
    expect($folder->mailbox())->toBe($mailbox);
    $query = $folder->messages();
    expect($query)->toBeInstanceOf(MessageQuery::class);
    expect($mailbox->selected($folder))->toBeFalse();
    expect($query->count())->toBe(0);
    expect($mailbox->selected($folder))->toBeTrue();
    $stream->assertWritten("TAG3 LOGOUT\r\n");
    $reconnected->assertWritten("TAG1 LOGIN \"foo\" \"{$expectedPassword}\"\r\n");
    $reconnected->assertWritten("TAG2 SELECT \"INBOX\"\r\n");

    $mailbox->reconnect();

    expect($mailbox->config('password'))->toBe($expectedPassword);
    $subsequent->assertWritten("TAG1 LOGIN \"foo\" \"{$expectedPassword}\"\r\n");
})->with([
    'unchanged password' => [null, 'old-password'],
    'replacement password' => ['new-password', 'new-password'],
    'empty password' => ['', ''],
]);

test('reconnect retains a replacement token after authentication fails', function () {
    $mailbox = new class(['host' => 'imap.example.com', 'username' => 'foo', 'password' => 'old-token', 'authentication' => 'xoauth2']) extends Mailbox
    {
        public array $connections = [];

        public function connect(?ConnectionInterface $connection = null): void
        {
            parent::connect($connection ?? array_shift($this->connections));
        }
    };

    $mailbox->connect(ImapConnection::fake([
        '* OK Ready',
        '+',
        'TAG1 OK Authenticated',
        'TAG2 OK Logged out',
    ]));
    $config = $mailbox->config();

    $failed = new FakeStream;
    $failed->feed([
        '* OK Ready',
        '+',
        'TAG1 NO Authentication failed',
        'TAG2 OK Logged out',
    ]);
    $subsequent = new FakeStream;
    $subsequent->feed(['* OK Ready', '+', 'TAG1 OK Authenticated']);
    $mailbox->connections = [new ImapConnection($failed), new ImapConnection($subsequent)];

    expect(fn () => $mailbox->reconnect(password: 'new-token'))->toThrow(ImapCommandException::class);
    expect($mailbox->config())->toBe([...$config, 'password' => 'new-token']);
    $failed->assertWritten("TAG1 AUTHENTICATE XOAUTH2\r\n");
    $failed->assertWritten(base64_encode("user=foo\1auth=Bearer new-token\1\1")."\r\n");

    $mailbox->reconnect();

    expect($mailbox->connected())->toBeTrue();
    expect($mailbox->config('password'))->toBe('new-token');
    $subsequent->assertWritten("TAG1 AUTHENTICATE XOAUTH2\r\n");
    $subsequent->assertWritten(base64_encode("user=foo\1auth=Bearer new-token\1\1")."\r\n");
});

test('unsupported authentication mechanisms do not fall back to login', function (string $mechanism) {
    $stream = new FakeStream;
    $stream->feed('* OK Ready');
    $mailbox = Mailbox::make(['authentication' => $mechanism]);

    expect(fn () => $mailbox->connect(new ImapConnection($stream)))
        ->toThrow(InvalidArgumentException::class, 'Unsupported authentication mechanism.');
    $stream->assertNotWritten("TAG1 LOGIN \"\" \"\"\r\n");
})->with(['plain', 'oauth', 'unsupported']);

test('connect throws exception with bad response', function () {
    $mailbox = Mailbox::make([
        'username' => 'foo',
        'password' => 'bar',
    ]);

    $mailbox->connect(ImapConnection::fake([
        '* OK Welcome to IMAP',
        'TAG1 BAD Authentication failed',
    ]));
})->throws(ImapCommandException::class, 'IMAP command "TAG1 LOGIN [redacted] [redacted]" failed. Response: "TAG1 BAD Authentication failed"');

test('connect presents a client certificate alongside password authentication', function (string $encryption, bool $validateCert, array $overrides, bool $verifyPeer, bool $verifyPeerName) {
    $stream = new class extends FakeStream
    {
        public function options(): array
        {
            return $this->connection['options'];
        }
    };

    $stream->feed(['* OK Welcome to IMAP', 'TAG1 OK Completed', 'TAG2 OK Completed']);

    $tls = [
        'cafile' => '/path/to/ca.pem',
        'local_cert' => '/path/to/client.pem',
        'local_pk' => '/path/to/client.key',
        'passphrase' => 'secret',
    ];

    $mailbox = Mailbox::make([
        'username' => 'foo',
        'password' => 'bar',
        'encryption' => $encryption,
        'validate_cert' => $validateCert,
        'tls' => [...$tls, ...$overrides],
    ]);

    $mailbox->connect(new ImapConnection($stream));

    $stream->assertWritten('LOGIN');
    expect($stream->options()['ssl'])->toBe([
        'verify_peer' => $verifyPeer,
        'verify_peer_name' => $verifyPeerName,
        ...$tls,
    ]);
})->with(['ssl', 'tls', 'starttls'])->with([
    'inherit both defaults' => [true, [], true, true],
    'override peer verification' => [false, ['verify_peer' => true], true, false],
    'override name verification' => [true, ['verify_peer_name' => false], true, false],
]);

test('connect authenticates with a client certificate over STARTTLS', function () {
    $stream = new FakeStream;
    $stream->feed([
        '* OK Welcome to IMAP',
        'TAG1 OK Begin TLS negotiation',
        '+',
        'TAG2 OK Authenticated',
    ]);

    $mailbox = Mailbox::make([
        'encryption' => 'starttls',
        'authentication' => 'external',
        'username' => 'foo@example.com',
        'tls' => ['local_cert' => '/path/to/client.pem'],
    ]);

    $mailbox->connect(new ImapConnection($stream));

    expect($mailbox->connected())->toBeTrue();
    $stream->assertWritten('TAG1 STARTTLS');
    $stream->assertWritten('TAG2 AUTHENTICATE EXTERNAL');
    $stream->assertWritten(base64_encode('foo@example.com'));
});

test('connect closes the connection when the server does not support external authentication', function () {
    $stream = new FakeStream;
    $stream->feed([
        '* OK Welcome to IMAP',
        'TAG1 NO Unsupported authentication mechanism',
    ]);

    $mailbox = Mailbox::make([
        'authentication' => 'external',
        'tls' => ['local_cert' => '/path/to/client.pem'],
    ]);

    expect(fn () => $mailbox->connect(new ImapConnection($stream)))
        ->toThrow(ImapCommandException::class, 'Unsupported authentication mechanism');
    expect($mailbox->connected())->toBeFalse();
    $stream->assertWritten('TAG1 AUTHENTICATE EXTERNAL');
    $stream->assertNotWritten('LOGIN');
});

test('mailboxes identified by different client certificates have distinct fingerprints', function () {
    $first = Mailbox::make([
        'authentication' => 'external',
        'tls' => ['local_cert' => '/path/to/first.pem'],
    ]);

    $second = Mailbox::make([
        'authentication' => 'external',
        'tls' => ['local_cert' => '/path/to/second.pem'],
    ]);

    expect($first->fingerprint())->not->toBe($second->fingerprint());
});

test('connect does not authenticate when the tls handshake fails', function (bool|int $result, string $authentication) {
    $stream = new class($result) extends FakeStream
    {
        public function __construct(protected bool|int $result) {}

        public function setSocketSetCrypto(bool $enabled, ?int $method): bool|int
        {
            return $this->result;
        }
    };

    $stream->feed([
        '* OK Welcome to IMAP',
        'TAG1 OK Begin TLS negotiation now',
        'TAG2 OK Authenticated',
    ]);

    $mailbox = Mailbox::make([
        'host' => 'imap.example.com',
        'encryption' => 'starttls',
        'authentication' => $authentication,
        'username' => 'foo',
        'password' => 'bar',
    ]);

    expect(fn () => $mailbox->connect(new ImapConnection($stream)))
        ->toThrow(ImapConnectionFailedException::class);

    expect($mailbox->connected())->toBeFalse();

    $stream->assertWritten('TAG1 STARTTLS');
    $stream->assertNotWritten('LOGIN');
    $stream->assertNotWritten('AUTHENTICATE');
})->with([false, 0])->with(['login', 'xoauth2', 'external']);

test('folder queries connect only when executed', function () {
    $mailbox = new class extends Mailbox
    {
        public function connect(?ConnectionInterface $connection = null): void
        {
            parent::connect($connection ?? ImapConnection::fake([
                '* OK Welcome to IMAP',
                'TAG1 OK Logged in',
                '* CAPABILITY IMAP4rev1 SPECIAL-USE',
                'TAG2 OK CAPABILITY completed',
                '* LIST (\\Sent) "/" "Outgoing"',
                'TAG3 OK LIST completed',
            ]));
        }
    };

    $folders = $mailbox->folders()->with(FolderData::SpecialUse);

    expect($mailbox->connected())->toBeFalse();
    expect($folders->get()->first()->path())->toBe('Outgoing');
    expect($mailbox->connected())->toBeTrue();
});

test('folders', function () {
    $mailbox = Mailbox::make();

    $mailbox->connect(ImapConnection::fake([
        '* OK Welcome to IMAP',
        'TAG1 OK Logged in',
        '* LIST (\\HasNoChildren) "/" "INBOX"',
        'TAG2 OK LIST completed',
    ]));

    $folders = $mailbox->folders()->get();

    expect($folders)->toHaveCount(1);
    expect($folders[0]->path())->toBe('INBOX');
    expect($folders[0]->attributes())->toBe(['\\HasNoChildren']);
});

test('inbox', function () {
    $mailbox = Mailbox::make();

    $mailbox->connect(ImapConnection::fake([
        '* OK Welcome to IMAP',
        'TAG1 OK Logged in',
        '* LIST (\\HasNoChildren) "/" "INBOX"',
        'TAG2 OK LIST completed',
    ]));

    $folder = $mailbox->inbox();

    expect($folder)->toBeInstanceOf(Folder::class);

    expect($folder->path())->toBe('INBOX');
    expect($folder->attributes())->toBe(['\\HasNoChildren']);
});

test('capabilities', function () {
    $mailbox = Mailbox::make([
        'username' => 'foo',
        'password' => 'bar',
    ]);

    $mailbox->connect(ImapConnection::fake([
        '* OK Welcome to IMAP',
        'TAG1 OK Logged in',
        '* CAPABILITY IMAP4rev1 STARTTLS AUTH=PLAIN',
        'TAG2 OK CAPABILITY completed',
    ]));

    expect($mailbox->capabilities()->all())->toBe([
        'IMAP4REV1',
        'STARTTLS',
        'AUTH=PLAIN',
    ]);

    expect($mailbox->capabilities()->supports('imap4rev1'))->toBeTrue();
    expect($mailbox->capabilities()->supports('AUTH'))->toBeTrue();
    expect($mailbox->capabilities()->supports('AUTH=PLAIN'))->toBeTrue();
    expect($mailbox->capabilities()->supports('AUTH=LOGIN'))->toBeFalse();
    expect($mailbox->capabilities()->supports('START'))->toBeFalse();
});
