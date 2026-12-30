<?php

use DirectoryTree\Imap\Connection\ConnectionInterface;
use DirectoryTree\Imap\Connection\ImapConnection;
use DirectoryTree\Imap\Connection\Streams\FakeStream;
use DirectoryTree\Imap\Exceptions\ImapCommandException;
use DirectoryTree\Imap\Exceptions\ImapConnectionFailedException;
use DirectoryTree\ImapEngine\Folder;
use DirectoryTree\ImapEngine\FolderData;
use DirectoryTree\ImapEngine\Mailbox;
use DirectoryTree\ImapEngine\MessageQuery;
use Tests\Support\ScriptedMailbox;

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

test('a copied mailbox starts with a fresh connection', function (Closure $copy): void {
    $mailbox = Mailbox::make(['host' => 'imap.example.com']);

    $mailbox->connect(ImapConnection::fake([
        '* OK [CAPABILITY IMAP4rev1] Welcome to IMAP',
        'TAG1 OK Logged in',
        'TAG2 OK SELECT completed',
        '* CAPABILITY IMAP4rev1 IDLE',
        'TAG3 OK CAPABILITY completed',
    ]));

    $inbox = new Folder($mailbox, 'INBOX');
    $mailbox->select($inbox);

    expect($mailbox->capabilities()->advertised())->toBe(['IMAP4REV1', 'IDLE']);

    $restored = $copy($mailbox);

    expect($mailbox->connected())->toBeTrue();
    expect($restored->config())->toBe($mailbox->config());
    expect($restored->connected())->toBeFalse();
    expect($restored->selected($inbox))->toBeFalse();

    $restored->connect(ImapConnection::fake([
        '* OK [CAPABILITY IMAP4rev1] Welcome to IMAP',
        'TAG1 OK Logged in',
        '* CAPABILITY IMAP4rev1 UIDPLUS',
        'TAG2 OK CAPABILITY completed',
    ]));

    expect($restored->capabilities()->advertised())->toBe(['IMAP4REV1', 'UIDPLUS']);
})->with([
    'serialized' => [fn (Mailbox $mailbox): Mailbox => unserialize(serialize($mailbox))],
    'cloned' => [fn (Mailbox $mailbox): Mailbox => clone $mailbox],
]);

test('connect', function () {
    $mailbox = Mailbox::make();

    $mailbox->connect(ImapConnection::fake([
        '* OK [CAPABILITY IMAP4rev1] Welcome to IMAP',
        'TAG1 OK Logged in',
    ]));

    expect($mailbox->connected())->toBeTrue();
});

test('login requires a TLS connection before sending credentials', function () {
    $connection = ImapConnection::fake(['* OK [CAPABILITY IMAP4rev1] Welcome']);
    $mailbox = Mailbox::make(['encryption' => null]);

    expect(fn () => $mailbox->connect($connection))->toThrow(LogicException::class, 'LOGIN requires a TLS connection.');
    expect($mailbox->connected())->toBeFalse();
    $connection->stream()->assertNotWritten('LOGIN');
});

test('a preauthenticated connection skips authentication and uses the greeting capabilities', function () {
    $connection = ImapConnection::fake([
        '* PREAUTH [CAPABILITY IMAP4rev1 IDLE] Ready',
        'TAG1 OK SELECT completed',
    ]);
    $mailbox = Mailbox::make();
    $mailbox->connect($connection);

    expect($mailbox->capabilities()->isSupported('IDLE'))->toBeTrue();
    $mailbox->inbox()->select();

    $connection->stream()->assertWritten('TAG1 SELECT "INBOX"');
    $connection->stream()->assertNotWritten('LOGIN');
    $connection->stream()->assertNotWritten('AUTHENTICATE');
    $connection->stream()->assertNotWritten('CAPABILITY');
});

test('a closed connection is replaced on demand without reusing its selection or capabilities', function () {
    $first = ImapConnection::fake([
        '* OK [CAPABILITY IMAP4rev1] Welcome', 'TAG1 OK LOGIN completed',
        '* CAPABILITY IMAP4rev1 IDLE', 'TAG2 OK CAPABILITY completed',
        '* OK [UIDVALIDITY 1]', 'TAG3 OK SELECT completed',
    ]);
    $second = ImapConnection::fake([
        '* OK [CAPABILITY IMAP4rev1] Welcome', 'TAG1 OK LOGIN completed',
        '* CAPABILITY IMAP4rev1 SORT', 'TAG2 OK CAPABILITY completed',
        '* OK [UIDVALIDITY 2]', 'TAG3 OK SELECT completed',
    ]);
    $mailbox = new ScriptedMailbox($first, $second);
    $folder = new Folder($mailbox, 'INBOX');

    expect($mailbox->capabilities()->isSupported('IDLE'))->toBeTrue();
    expect($folder->select()->uidValidity())->toBe(1);

    $first->disconnect();

    expect($mailbox->selected($folder))->toBeFalse();
    expect($mailbox->connected())->toBeFalse();
    expect($mailbox->capabilities()->isSupported('SORT'))->toBeTrue();
    expect($folder->select()->uidValidity())->toBe(2);
    $second->disconnect();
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
        '* OK [CAPABILITY IMAP4rev1] Ready',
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
        '* OK [CAPABILITY IMAP4rev1] Ready',
        'TAG1 OK [CAPABILITY IMAP4rev1] Logged in',
        'TAG2 OK Selected',
        '* SEARCH',
        'TAG3 OK SEARCH completed',
        'TAG4 OK Logged out',
    ]);
    $subsequent = new FakeStream;
    $subsequent->feed(['* OK [CAPABILITY IMAP4rev1] Ready', 'TAG1 OK Logged in']);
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
        '* OK [CAPABILITY IMAP4rev1] Welcome to IMAP',
        'TAG1 BAD Authentication failed',
    ]));
})->throws(ImapCommandException::class, 'IMAP command "LOGIN" failed. Response: "TAG1 BAD Authentication failed"');

test('connect presents a client certificate alongside password authentication', function (string $encryption, bool $validateCert, array $overrides, bool $verifyPeer, bool $verifyPeerName) {
    $stream = new class extends FakeStream
    {
        public function options(): array
        {
            return $this->connection['options'];
        }
    };

    $stream->feed($encryption === 'starttls' ? [
        '* OK [CAPABILITY IMAP4rev1 STARTTLS LOGINDISABLED] Welcome',
        'TAG1 OK Begin TLS negotiation',
        '* CAPABILITY IMAP4rev1',
        'TAG2 OK CAPABILITY completed',
        'TAG3 OK Logged in',
    ] : [
        '* OK [CAPABILITY IMAP4rev1] Welcome',
        'TAG1 OK Logged in',
    ]);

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

        public function setCrypto(bool $enabled, ?int $method): bool|int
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
                '* OK [CAPABILITY IMAP4rev1] Welcome to IMAP',
                'TAG1 OK Logged in',
                '* CAPABILITY IMAP4rev1 LIST-EXTENDED SPECIAL-USE',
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
        '* OK [CAPABILITY IMAP4rev1] Welcome to IMAP',
        'TAG1 OK Logged in',
        '* LIST (\\HasNoChildren) "/" "INBOX"',
        'TAG2 OK LIST completed',
    ]));

    $folders = $mailbox->folders()->get();

    expect($folders)->toHaveCount(1);
    expect($folders[0]->path())->toBe('INBOX');
    expect($folders[0]->attributes())->toBe(['\\HasNoChildren']);
});

test('inbox queries connect only when executed and skip the folder lookup', function () {
    $connection = ImapConnection::fake([
        '* OK [CAPABILITY IMAP4rev1] Welcome', 'TAG1 OK [CAPABILITY IMAP4rev1] LOGIN completed',
        'TAG2 OK SELECT completed',
        '* SEARCH 3 5', 'TAG3 OK SEARCH completed',
    ]);
    $mailbox = new ScriptedMailbox($connection);

    $inbox = $mailbox->inbox();
    $query = $inbox->messages()->unseen();

    expect($inbox)->toBeInstanceOf(Folder::class);
    expect($inbox->path())->toBe('INBOX');
    expect($inbox->name())->toBe('INBOX');
    expect($mailbox->connected())->toBeFalse();

    expect($query->count())->toBe(2);
    $connection->stream()->assertNotWritten('LIST');
    $connection->stream()->assertWritten('TAG2 SELECT "INBOX"');
    $connection->stream()->assertWritten('TAG3 UID SEARCH UNSEEN');
    $connection->disconnect();
});

test('the inbox loads its delimiter and attributes together on first access', function () {
    $connection = ImapConnection::fake([
        '* OK [CAPABILITY IMAP4rev1] Welcome', 'TAG1 OK LOGIN completed',
        '* LIST (\\HasChildren) "." "INBOX"', 'TAG2 OK LIST completed',
    ]);
    $mailbox = new ScriptedMailbox($connection);
    $inbox = $mailbox->inbox();

    expect($mailbox->connected())->toBeFalse();
    expect($inbox->delimiter())->toBe('.');
    expect($inbox->attributes())->toBe(['\\HasChildren']);
    expect($inbox->toArray())->toBe([
        'path' => 'INBOX',
        'attributes' => ['\\HasChildren'],
        'delimiter' => '.',
    ]);
    $connection->stream()->assertWritten('TAG2 LIST "" "INBOX"');
    $connection->disconnect();
});

test('the inbox matches a server-listed inbox regardless of case', function () {
    $connection = ImapConnection::fake([
        '* OK [CAPABILITY IMAP4rev1] Welcome', 'TAG1 OK LOGIN completed',
        '* LIST () "/" "Inbox"', 'TAG2 OK LIST completed',
        'TAG3 OK SELECT completed',
    ]);
    $mailbox = new ScriptedMailbox($connection);
    $listed = $mailbox->folders()->findOrFail('INBOX');
    $listed->select();

    expect($mailbox->selected($mailbox->inbox()))->toBeTrue();
    expect($mailbox->inbox()->is($listed))->toBeTrue();
    expect((new Folder($mailbox, 'Archive'))->is(new Folder($mailbox, 'archive')))->toBeFalse();
    $connection->disconnect();
});

test('an inbox can be serialized before loading its metadata', function () {
    $inbox = unserialize(serialize(Mailbox::make()->inbox()));
    $connection = ImapConnection::fake([
        '* OK [CAPABILITY IMAP4rev1] Welcome', 'TAG1 OK LOGIN completed',
        '* LIST () "." "INBOX"', 'TAG2 OK LIST completed',
    ]);
    $inbox->mailbox()->connect($connection);

    expect($inbox->jsonSerialize())->toBe([
        'path' => 'INBOX',
        'attributes' => [],
        'delimiter' => '.',
    ]);
    expect($inbox->attributes())->toBe([]);
    $connection->disconnect();
});

test('capabilities', function () {
    $mailbox = Mailbox::make([
        'username' => 'foo',
        'password' => 'bar',
    ]);

    $mailbox->connect(ImapConnection::fake([
        '* OK [CAPABILITY IMAP4rev1] Welcome to IMAP',
        'TAG1 OK Logged in',
        '* CAPABILITY IMAP4rev1 STARTTLS AUTH=PLAIN',
        'TAG2 OK CAPABILITY completed',
    ]));

    expect($mailbox->capabilities()->advertised())->toBe([
        'IMAP4REV1',
        'STARTTLS',
        'AUTH=PLAIN',
    ]);

    expect($mailbox->capabilities()->isSupported('imap4rev1'))->toBeTrue();
    expect($mailbox->capabilities()->isSupported('AUTH'))->toBeTrue();
    expect($mailbox->capabilities()->isSupported('AUTH=PLAIN'))->toBeTrue();
    expect($mailbox->capabilities()->isSupported('AUTH=LOGIN'))->toBeFalse();
    expect($mailbox->capabilities()->isSupported('START'))->toBeFalse();
});

test('mailbox xoauth2 configuration uses challenge based authentication', function () {
    $stream = new FakeStream;
    $stream->feed([
        '* OK Ready',
        '+',
        'TAG1 OK Authenticated',
    ]);

    $mailbox = Mailbox::make([
        'username' => 'foo',
        'password' => 'secret',
        'authentication' => 'xoauth2',
    ]);
    $mailbox->connect(new ImapConnection($stream));

    $stream->assertWritten("TAG1 AUTHENTICATE XOAUTH2\r\n");
    $stream->assertWritten(base64_encode("user=foo\1auth=Bearer secret\1\1")."\r\n");
    expect($mailbox->connected())->toBeTrue();
});
