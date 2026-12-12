<?php

use DirectoryTree\ImapEngine\AppendResult;
use DirectoryTree\ImapEngine\Authentication;
use DirectoryTree\ImapEngine\Authentication\External;
use DirectoryTree\ImapEngine\Authentication\XOAuth2;
use DirectoryTree\ImapEngine\Connection\CommandArgument;
use DirectoryTree\ImapEngine\Connection\ImapConnection;
use DirectoryTree\ImapEngine\Connection\ImapQueryBuilder;
use DirectoryTree\ImapEngine\Connection\Loggers\LoggerInterface;
use DirectoryTree\ImapEngine\Connection\Responses\Response;
use DirectoryTree\ImapEngine\Connection\Responses\UntaggedResponse;
use DirectoryTree\ImapEngine\Connection\Streams\FakeStream;
use DirectoryTree\ImapEngine\Connection\Streams\ImapStream;
use DirectoryTree\ImapEngine\Enums\ImapIdentifier;
use DirectoryTree\ImapEngine\Exceptions\ImapCommandException;
use DirectoryTree\ImapEngine\Exceptions\ImapConnectionFailedException;
use DirectoryTree\ImapEngine\Fetch\ChangedSince;
use DirectoryTree\ImapEngine\Fetch\ModifierInterface;
use DirectoryTree\ImapEngine\FetchResult;
use DirectoryTree\ImapEngine\StoreResult;

use function PHPUnit\Framework\fail;

test('store rejects injected flags before writing to the stream', function () {
    $stream = new FakeStream;
    $stream->open();

    $connection = new ImapConnection($stream);

    expect(fn () => $connection->store(1, ["Seen)\r\nX1 CREATE Injected\r\nX2 NOOP ("]))
        ->toThrow(InvalidArgumentException::class);

    $stream->assertNotWritten('TAG1');
});

test('append rejects injected flags before writing to the stream', function () {
    $stream = new FakeStream;
    $stream->open();

    $connection = new ImapConnection($stream);

    expect(fn () => $connection->append('INBOX', "Subject: Test\r\n\r\nBody", ["Seen)\r\nX1 NOOP ("]))
        ->toThrow(InvalidArgumentException::class);

    $stream->assertNotWritten('TAG1');
});

test('send validates all tokens before writing a literal command', function () {
    $stream = new FakeStream;
    $stream->open();

    $connection = new ImapConnection($stream);

    expect(fn () => $connection->send('APPEND', [['{5}', 'hello'], "\r\nX1 NOOP"]))
        ->toThrow(InvalidArgumentException::class);

    $stream->assertNotWritten('TAG1');
});

test('store accepts system flags and custom keywords', function () {
    $stream = new FakeStream;
    $stream->open();
    $stream->feed(['* OK Welcome to IMAP', 'TAG1 OK STORE completed']);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');
    $connection->store(1, ['\\Seen', 'Important', '$Junk']);

    $stream->assertWritten('TAG1 UID STORE 1 +FLAGS.SILENT (\\Seen Important $Junk)');
});

test('raw command arguments reject injected commands before writing', function (string $method, array $arguments) {
    $stream = new FakeStream;
    $stream->open();

    $connection = new ImapConnection($stream);

    expect(fn () => $connection->{$method}(...$arguments))->toThrow(InvalidArgumentException::class);

    $stream->assertNotWritten('TAG1');
})->with([
    ['status', ['INBOX', ["MESSAGES)\r\nX1 NOOP"]]],
    ['fetch', [1, ["BODY[1]\r\nX1 NOOP"]]],
    ['fetch', [["1\r\nX1 NOOP"], ['FLAGS']]],
    ['copy', [["1\r\nX1 NOOP"], 'Archive']],
    ['move', [["1\r\nX1 NOOP"], 'Archive']],
    ['store', [["1\r\nX1 NOOP"], ['\\Seen']]],
    ['store', [1, ['\\Seen'], "+FLAGS\r\nX1 NOOP"]],
]);

test('header names reject injected commands before writing', function () {
    $stream = new FakeStream;
    $stream->open();

    $connection = new ImapConnection($stream);

    expect(function () use ($connection) {
        $query = (new ImapQueryBuilder)->header("Subject\r\nX1 NOOP", 'test');

        $connection->search($query->compile()->toSearchTokens());
    })->toThrow(InvalidArgumentException::class);

    $stream->assertNotWritten('TAG1');
});

test('connection reads parsed replies and logs protocol lines with optional redaction', function () {
    $stream = new FakeStream;
    $stream->feed(['* OK Welcome', '* 4 EXISTS']);
    $logger = new class implements LoggerInterface
    {
        public array $sent = [];

        public array $received = [];

        public function sent(string $message): void
        {
            $this->sent[] = $message;
        }

        public function received(string $message): void
        {
            $this->received[] = $message;
        }
    };
    $connection = new ImapConnection($stream, $logger);
    $connection->connect('localhost');

    $connection->write('DONE');
    $connection->write('secret', sensitive: true);
    $response = $connection->read();

    expect($response)->toBeInstanceOf(UntaggedResponse::class);
    expect((string) $response)->toBe('* 4 EXISTS');
    expect($logger->sent)->toBe(['DONE', '[redacted]']);
    expect($logger->received)->toBe(['* OK Welcome', '* 4 EXISTS']);
    $stream->assertWritten("DONE\r\n");
    $stream->assertWritten("secret\r\n");
    $connection->disconnect();
});

test('connection exposes its underlying stream for transport settings', function (bool $result) {
    $stream = new class($result) extends FakeStream
    {
        public int $timeout = 60;

        public function __construct(protected bool $result) {}

        public function setTimeout(int $seconds): bool
        {
            $this->timeout = $seconds;

            return $this->result;
        }
    };
    $connection = new ImapConnection($stream);

    expect($connection->stream())->toBe($stream);
    expect($connection->stream()->setTimeout(120))->toBe($result);
    expect($stream->timeout)->toBe(120);
})->with([
    'accepted' => true,
    'rejected' => false,
]);

test('connect success', function () {
    $stream = new FakeStream;

    $stream->feed('* Ok Welcome to IMAP');

    $connection = new ImapConnection($stream);

    expect($connection->connected())->toBeFalse();

    $connection->connect('imap.example.com', 143);

    expect($connection->connected())->toBeTrue();
});

test('connect rejects client certificates on a plaintext connection', function () {
    $stream = new FakeStream;

    $connection = new ImapConnection($stream);

    expect(fn () => $connection->connect('imap.example.com', options: [
        'tls' => ['local_cert' => '/path/to/client.pem'],
    ]))->toThrow(InvalidArgumentException::class, 'TLS options require an encrypted connection.');

    expect($stream->opened())->toBeFalse();
});

test('failed connection redacts TLS options in the stack trace', function (string $encryption, string $exception, array $frames) {
    $ignoreArgs = ini_set('zend.exception_ignore_args', '0');

    try {
        $connection = new ImapConnection(new ImapStream);
        $connection->connect('127.0.0.1', 0, [
            'encryption' => $encryption,
            'tls' => ['passphrase' => 'test-passphrase'],
        ]);

        fail('The connection should have failed.');
    } catch (Throwable $e) {
        expect($e)->toBeInstanceOf($exception);

        foreach ($frames as $method => $argument) {
            $frame = array_values(array_filter($e->getTrace(), fn (array $frame) => $frame['function'] === $method))[0];

            expect($frame['args'][$argument])->toBeInstanceOf(SensitiveParameterValue::class);
        }
    } finally {
        ini_set('zend.exception_ignore_args', $ignoreArgs);
    }
})->with([
    ['tls', ImapConnectionFailedException::class, ['open' => 4, 'connect' => 2]],
    ['tcp', InvalidArgumentException::class, ['getTlsOptions' => 1, 'getSocketOptions' => 1, 'connect' => 2]],
]);

test('connect failure', function () {
    $stream = new FakeStream;
    $stream->open();

    $stream->feed('* BAD');

    $connection = new ImapConnection($stream);

    $connection->connect('imap.example.com', 143);
})->throws(ImapConnectionFailedException::class);

test('login success', function () {
    $stream = new FakeStream;
    $stream->open();

    $stream->feed([
        '* OK Welcome to IMAP',
        'TAG1 OK Logged in',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');

    $connection->login('foo', 'bar');

    $stream->assertWritten('TAG1 LOGIN "foo" "bar"');
});

test('login failure', function () {
    $stream = new FakeStream;
    $stream->open();

    $stream->feed([
        '* OK Welcome to IMAP',
        'TAG1 BAD Authentication failed',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');

    $connection->login('foo', 'bar');
})->throws(ImapCommandException::class, 'IMAP command "TAG1 LOGIN [redacted] [redacted]" failed. Response: "TAG1 BAD Authentication failed"');

test('login redacts credentials when the server rejects a literal', function () {
    $stream = new FakeStream;
    $stream->open();
    $stream->feed([
        '* OK Welcome to IMAP',
        'TAG1 NO Authentication unavailable',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');

    expect(fn () => $connection->login('username', 'café-password'))
        ->toThrow(ImapCommandException::class, "TAG1 LOGIN [redacted] {14}\r\n[redacted]");

    $stream->assertNotWritten('café-password');
});

test('a rejected login literal hides command arguments in the stack trace', function () {
    $stream = new FakeStream;
    $stream->open();
    $stream->feed([
        '* OK Welcome to IMAP',
        'TAG1 NO Authentication unavailable',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');

    $ignoreArgs = ini_set('zend.exception_ignore_args', '0');

    try {
        expect(fn () => $connection->login('username', 'café-password'))
            ->toThrow(function (ImapCommandException $exception) {
                $arguments = array_column($exception->getTrace(), 'args', 'function');

                expect($arguments['make'][0])->toBeInstanceOf(SensitiveParameterValue::class);
                expect($arguments['assertContinuationResponse'][0])->toBeInstanceOf(SensitiveParameterValue::class);
                expect($arguments['send'][1])->toBeInstanceOf(SensitiveParameterValue::class);
            });
    } finally {
        ini_set('zend.exception_ignore_args', $ignoreArgs);
    }
});

test('logout success', function () {
    $stream = new FakeStream;
    $stream->open();

    $stream->feed([
        '* OK Welcome to IMAP',
        '* BYE Logging out',
        'TAG1 OK Logged out',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');

    $connection->logout();

    $stream->assertWritten('TAG1 LOGOUT');
    expect($connection->connected())->toBeFalse();
});

test('logout failure', function () {
    $stream = new FakeStream;
    $stream->open();

    $stream->feed([
        '* OK Welcome to IMAP',
        'TAG1 BAD Logout failed',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');

    expect(fn () => $connection->logout())->toThrow(ImapCommandException::class);

    $stream->assertWritten('TAG1 LOGOUT');
    expect($connection->connected())->toBeFalse();
});

test('authenticate success', function () {
    $stream = new FakeStream;
    $stream->open();

    $stream->feed([
        '* OK Welcome to IMAP',
        '+',
        'TAG1 OK Authenticated',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');

    (new Authentication($connection, new XOAuth2('foo', 'bar')))->authenticate();

    $stream->assertWritten('TAG1 AUTHENTICATE XOAUTH2');
    $stream->assertWritten('dXNlcj1mb28BYXV0aD1CZWFyZXIgYmFyAQE=');
});

test('authenticate failure', function () {
    $stream = new FakeStream;
    $stream->open();

    $stream->feed([
        '* OK Welcome to IMAP',
        'TAG1 BAD Authentication failed',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');

    (new Authentication($connection, new XOAuth2('foo', 'bar')))->authenticate();
})->throws(ImapCommandException::class, 'IMAP command "TAG1 AUTHENTICATE [redacted]" failed. Response: "TAG1 BAD Authentication failed"');

test('external authentication sends the authorization identity after the continuation', function (string $user) {
    $stream = new FakeStream;
    $stream->feed(['* OK Welcome to IMAP', '+', 'TAG1 OK Authenticated']);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com', options: ['encryption' => 'tls']);

    expect((new Authentication($connection, new External($user)))->authenticate()->successful())->toBeTrue();

    $stream->assertWritten("TAG1 AUTHENTICATE EXTERNAL\r\n");
    $stream->assertWritten(base64_encode($user)."\r\n");
})->with(['foo@example.com', '']);

test('external authentication stops if the server rejects the mechanism', function () {
    $stream = new FakeStream;
    $stream->feed(['* OK Welcome to IMAP', 'TAG1 NO Unsupported mechanism']);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com', options: ['encryption' => 'tls']);

    expect(fn () => (new Authentication($connection, new External('foo')))->authenticate())->toThrow(ImapCommandException::class);

    $stream->assertNotWritten(base64_encode('foo'));
});

test('external authentication requires a TLS connection', function () {
    $stream = new FakeStream;
    $stream->feed('* OK Welcome to IMAP');

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');

    expect(fn () => (new Authentication($connection, new External('foo')))->authenticate())->toThrow(LogicException::class);

    $stream->assertNotWritten('AUTHENTICATE');
});

test('failed authentication does not expose credentials in the stack trace', function (string $method) {
    // Arguments are left out of traces when this is enabled (as in php.ini-production), which would hide the leak.
    $ignoreArgs = ini_set('zend.exception_ignore_args', '0');

    $stream = new FakeStream;
    $stream->open();

    $stream->feed([
        '* OK Welcome to IMAP',
        'TAG1 NO [AUTHENTICATIONFAILED] Invalid credentials',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');

    try {
        if ($method === 'login') {
            $connection->login('foo', 'secret');
        } else {
            $connection->authenticate('XOAUTH2', 'secret')->current();
        }

        fail('The authentication should have failed.');
    } catch (ImapCommandException $e) {
        $frame = array_values(array_filter($e->getTrace(), fn (array $frame) => $frame['function'] === $method))[0];

        expect($frame['args'][1])->toBeInstanceOf(SensitiveParameterValue::class);
    } finally {
        ini_set('zend.exception_ignore_args', $ignoreArgs);
    }
})->with(['login', 'authenticate']);

test('start tls success', function () {
    $stream = new FakeStream;
    $stream->open();

    $stream->feed([
        '* OK Welcome to IMAP',
        'TAG1 OK Begin TLS negotiation now',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');

    $connection->startTls();

    $stream->assertWritten('TAG1 STARTTLS');
});

test('start tls failure', function () {
    $stream = new FakeStream;
    $stream->open();

    $stream->feed([
        '* OK Welcome to IMAP',
        'TAG1 BAD TLS negotiation failed',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');

    $connection->startTls();
})->throws(ImapCommandException::class, 'IMAP command "TAG1 STARTTLS" failed. Response: "TAG1 BAD TLS negotiation failed"');

test('start tls disconnects when encryption is not established', function (bool|int $result) {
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
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');

    expect(fn () => $connection->startTls())->toThrow(ImapConnectionFailedException::class);
    expect($connection->connected())->toBeFalse();

    $stream->assertWritten('TAG1 STARTTLS');
    $stream->assertNotWritten('LOGOUT');
})->with([false, 0]);

test('done', function () {
    $stream = new FakeStream;
    $stream->open();

    $stream->feed([
        '* OK Welcome to IMAP',
        '+ idling',
        '* 1 EXISTS',
        'TAG1 OK Completed',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');

    $session = $connection->idle();
    $idle = $session->responses(30);
    $idle->current();

    expect($session->finish())->toBeEmpty();

    $stream->assertWritten('DONE');
});

test('disconnect', function () {
    $stream = new FakeStream;
    $stream->open();

    $stream->feed('* OK Welcome to IMAP');

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');

    expect($connection->connected())->toBeTrue();

    $connection->disconnect();

    expect($connection->connected())->toBeFalse();
});

test('select folder', function () {
    $stream = new FakeStream;
    $stream->open();

    $stream->feed([
        '* OK Welcome to IMAP',
        '* 1 EXISTS',
        'TAG1 OK SELECT completed',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');

    $result = $connection->select('INBOX');

    $stream->assertWritten('TAG1 SELECT "INBOX"');

    expect($result->responses()->untagged())->toHaveCount(1);
});

test('examine folder', function () {
    $stream = new FakeStream;
    $stream->open();

    $stream->feed([
        '* OK Welcome to IMAP',
        '* 1 EXISTS',
        'TAG1 OK EXAMINE completed',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');

    $result = $connection->examine('INBOX');

    $stream->assertWritten('TAG1 EXAMINE "INBOX"');

    expect($result->responses()->untagged())->toHaveCount(1);
});

test('status folder', function () {
    $stream = new FakeStream;
    $stream->open();

    $stream->feed([
        '* OK Welcome to IMAP',
        '* STATUS "INBOX" (MESSAGES 10 UNSEEN 2 RECENT 0 UIDNEXT 11 UIDVALIDITY 123)',
        'TAG1 OK STATUS completed',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');

    $response = $connection->status('INBOX');

    $stream->assertWritten('TAG1 STATUS "INBOX" (MESSAGES UNSEEN UIDNEXT UIDVALIDITY)');

    expect($response->type()->is('STATUS'))->toBeTrue();
});

test('create folder', function () {
    $stream = new FakeStream;
    $stream->open();

    $stream->feed([
        '* OK Welcome to IMAP',
        '* LIST (\\HasNoChildren) "." "NewFolder"',
        'TAG1 OK CREATE completed',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');

    $responses = $connection->create('NewFolder');

    $stream->assertWritten('TAG1 CREATE "NewFolder"');

    expect($responses->count())->toBeGreaterThan(0);
});

test('delete folder', function () {
    $stream = new FakeStream;
    $stream->open();

    $stream->feed([
        '* OK Welcome to IMAP',
        'TAG1 OK DELETE completed',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');

    $response = $connection->delete('OldFolder');

    $stream->assertWritten('TAG1 DELETE "OldFolder"');

    expect($response->successful())->toBeTrue();
});

test('rename folder', function () {
    $stream = new FakeStream;
    $stream->open();

    $stream->feed([
        '* OK Welcome to IMAP',
        'TAG1 OK RENAME completed',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');

    $response = $connection->rename('OldFolder', 'NewFolder');

    $stream->assertWritten('TAG1 RENAME "OldFolder" "NewFolder"');

    expect($response->successful())->toBeTrue();
});

test('subscribe folder', function () {
    $stream = new FakeStream;
    $stream->open();

    $stream->feed([
        '* OK Welcome to IMAP',
        'TAG1 OK SUBSCRIBE completed',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');

    $response = $connection->subscribe('Inbox');

    $stream->assertWritten('TAG1 SUBSCRIBE "Inbox"');

    expect($response->successful())->toBeTrue();
});

test('unsubscribe folder', function () {
    $stream = new FakeStream;
    $stream->open();

    $stream->feed([
        '* OK Welcome to IMAP',
        'TAG1 OK UNSUBSCRIBE completed',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');

    $response = $connection->unsubscribe('Inbox');
    $stream->assertWritten('TAG1 UNSUBSCRIBE "Inbox"');

    expect($response->successful())->toBeTrue();
});

test('list folders', function () {
    $stream = new FakeStream;
    $stream->open();

    $stream->feed([
        '* OK Welcome to IMAP',
        '* LIST (\\Noselect) "." "Folder1"',
        'TAG1 OK LIST completed',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');

    $responses = $connection->list('', '*');

    $stream->assertWritten('TAG1 LIST "" "*"');

    expect($responses->count())->toBeGreaterThan(0);
});

test('list folders with return options', function () {
    $stream = new FakeStream;
    $stream->open();

    $stream->feed([
        '* OK Welcome to IMAP',
        '* LIST (\\Sent) "/" "Sent"',
        'TAG1 OK LIST completed',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');

    $responses = $connection->list('', '*', return: ['SPECIAL-USE']);

    $stream->assertWritten('TAG1 LIST "" "*" RETURN (SPECIAL-USE)');

    expect($responses)->toHaveCount(1);
});

test('append message', function () {
    $stream = new FakeStream;
    $stream->open();

    $stream->feed([
        '* OK Welcome to IMAP',
        '+ Ready',
        'TAG1 OK [AppendUid 1234567890 42] APPEND completed',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');

    $result = $connection->append('INBOX', 'Test message', ['\\Seen']);

    $stream->assertWritten('TAG1 APPEND "INBOX" (\Seen) {12}');
    $stream->assertWritten('Test message');

    expect($result)->toBeInstanceOf(AppendResult::class);
    expect($result->uidValidity())->toBe(1234567890);
    expect($result->uid())->toBe(42);
});

test('append message with internal date', function () {
    $stream = new FakeStream;
    $stream->open();

    $stream->feed([
        '* OK Welcome to IMAP',
        '+ Ready',
        'TAG1 OK APPEND completed',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');

    $result = $connection->append(
        'INBOX',
        'Test message',
        ['\\Seen'],
        new DateTimeImmutable('2026-09-01 12:34:56 -04:00'),
    );

    $stream->assertWritten('TAG1 APPEND "INBOX" (\Seen) "01-Sep-2026 12:34:56 -0400" {12}');
    $stream->assertWritten('Test message');

    expect($result->uidValidity())->toBeNull();
    expect($result->uid())->toBeNull();
});

test('append sends literal data after receiving a continuation response', function () {
    $stream = new FakeStream;
    $stream->open();

    $stream->feed([
        '* OK Welcome to IMAP',
        '+ Ready for literal data',
        'TAG1 OK APPEND completed',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');

    $message = "Subject: probe\r\n\r\nbody";

    $connection->append('INBOX', $message);

    $stream->assertWritten('TAG1 APPEND "INBOX" {22}');
    $stream->assertWritten($message);
});

test('append does not send literal data when the server rejects the command', function () {
    $stream = new FakeStream;
    $stream->open();

    $stream->feed([
        '* OK Welcome to IMAP',
        'TAG1 NO [TRYCREATE] No such mailbox',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');

    $message = "Subject: probe\r\n\r\nbody";

    expect(fn () => $connection->append('Missing', $message))
        ->toThrow(ImapCommandException::class);

    $stream->assertWritten('TAG1 APPEND "Missing" {22}');
    $stream->assertNotWritten($message);
});

test('send does not wait before sending non-synchronizing literal data', function () {
    $stream = new FakeStream;
    $stream->open();

    $stream->feed('* OK Welcome to IMAP');

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');

    $connection->send('APPEND', [
        '"INBOX"',
        ['{4+}', 'test'],
    ]);

    $stream->assertWritten('TAG1 APPEND "INBOX" {4+}');
    $stream->assertWritten('test');
});

test('copy messages', function () {
    $stream = new FakeStream;
    $stream->open();

    $stream->feed([
        '* OK Welcome to IMAP',
        'TAG1 OK [COPYUID 777 1:3 42:44] UID COPY completed',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');

    $result = $connection->copy('1:3', 'Archive');

    expect($result->uid())->toBeNull();
    $stream->assertWritten('TAG1 UID COPY 1:3 "Archive"');
});

test('move messages', function () {
    $stream = new FakeStream;
    $stream->open();

    $stream->feed([
        '* OK Welcome to IMAP',
        'TAG1 OK UID MOVE completed',
    ]);
    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');

    $connection->move([1, 2, 3], 'Archive');

    $stream->assertWritten('TAG1 UID MOVE 1:3 "Archive"');
});

test('move retains the tagged completion and raw responses for that command', function () {
    $connection = ImapConnection::fake([
        '* OK Welcome',
        '* OK [COPYUID 777 7 42] Moved UIDs',
        '* 3 EXPUNGE',
        'TAG1 OK MOVE completed',
        'TAG2 OK MOVE completed',
    ]);
    $connection->connect('imap.example.com');

    $first = $connection->move(7, 'Archive');
    $second = $connection->move(8, 'Archive');

    expect($first->uid())->toBe(42);
    expect($first->responses())->toHaveCount(3);
    expect($first->response())->toBe($first->responses()->last());
    expect((string) $first->response())->toBe('TAG1 OK MOVE completed');
    expect($second->uid())->toBeNull();
    $connection->disconnect();
});

test('move requires successful completion even after receiving a destination UID', function () {
    $connection = ImapConnection::fake([
        '* OK Welcome',
        '* OK [COPYUID 777 7 42] Moved UIDs',
        'TAG1 NO MOVE failed',
    ]);
    $connection->connect('imap.example.com');

    expect(fn () => $connection->move(7, 'Archive'))->toThrow(ImapCommandException::class);
    $connection->disconnect();
});

test('store flags', function () {
    $stream = new FakeStream;
    $stream->open();

    $stream->feed([
        '* OK Welcome to IMAP',
        'TAG1 OK UID STORE completed',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');

    $response = $connection->store('1:3', ['\\Seen']);

    $stream->assertWritten('TAG1 UID STORE 1:3 +FLAGS.SILENT (\\Seen)');

    expect($response)->toBeInstanceOf(StoreResult::class);
    expect($response->response()->successful())->toBeTrue();
    expect($response->messages())->toBeEmpty();
    expect($response->modified()->all())->toBe([]);
});

test('uid fetch with uid', function () {
    $stream = new FakeStream;
    $stream->open();

    $stream->feed([
        '* OK Welcome to IMAP',
        '* 1 FETCH (UID 123)',
        'TAG1 OK UID FETCH completed',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');

    $responses = $connection->fetch(123, 'UID');

    $stream->assertWritten('TAG1 UID FETCH 123 (UID)');

    expect($responses)->toBeInstanceOf(FetchResult::class);
    expect($responses->messages()[0]->uid())->toBe(123);
});

test('uid fetch with message number', function () {
    $stream = new FakeStream;
    $stream->open();

    $stream->feed([
        '* OK Welcome to IMAP',
        '* 1 FETCH (UID 123)',
        'TAG1 OK UID FETCH completed',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');

    $responses = $connection->fetch(1, 'UID', identifier: ImapIdentifier::MessageNumber);

    $stream->assertWritten('TAG1 FETCH 1 (UID)');

    expect($responses)->toBeInstanceOf(FetchResult::class);
    expect($responses->messages()[0]->uid())->toBe(123);
});

test('text fetch with peek', function () {
    $stream = new FakeStream;
    $stream->open();

    $stream->feed([
        '* OK Welcome to IMAP',
        '* 1 FETCH (UID 1 BODY[TEXT] {14}',
        'Hello World!',
        ')',
        'TAG1 OK UID FETCH completed',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');

    $responses = $connection->fetch(1, 'BODY.PEEK[TEXT]');

    $stream->assertWritten('TAG1 UID FETCH 1 (BODY.PEEK[TEXT])');

    expect($responses->messages()[0]->body())->toBe("Hello World!\r\n");
});

test('header fetch with peek', function () {
    $stream = new FakeStream;
    $stream->open();

    $stream->feed([
        '* OK Welcome to IMAP',
        '* 1 FETCH (UID 1 BODY[HEADER] {14}',
        'Hello World!',
        ')',
        'TAG1 OK UID FETCH completed',
    ]);
    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');

    $responses = $connection->fetch(1, 'BODY.PEEK[HEADER]');

    $stream->assertWritten('TAG1 UID FETCH 1 (BODY.PEEK[HEADER])');

    expect($responses->messages()[0]->head())->toBe("Hello World!\r\n");
});

test('flags fetch', function () {
    $stream = new FakeStream;
    $stream->open();

    $stream->feed([
        '* OK Welcome to IMAP',
        '* 1 FETCH (UID 1 FLAGS (\\Seen))',
        'TAG1 OK UID FETCH completed',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');

    $responses = $connection->fetch(1, 'FLAGS');

    $stream->assertWritten('TAG1 UID FETCH 1 (FLAGS)');

    expect($responses->messages()[0]->flags())->toBe(['\\Seen']);
});

test('sizes fetch', function () {
    $stream = new FakeStream;
    $stream->open();

    $stream->feed([
        '* OK Welcome to IMAP',
        '* 1 FETCH (UID 1 RFC822.SIZE 1024)',
        'TAG1 OK UID FETCH completed',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');

    $responses = $connection->fetch(1, 'RFC822.SIZE');

    $stream->assertWritten('TAG1 UID FETCH 1 (RFC822.SIZE)');

    expect($responses->messages()[0]->size())->toBe(1024);
});

test('search sends literal arguments as supplied', function (array $params, string $expected) {
    $stream = new FakeStream;
    $stream->open();
    $stream->feed([
        '* OK Welcome to IMAP',
        '+ Ready for literal data',
        '* SEARCH',
        'TAG1 OK SEARCH completed',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');
    $connection->search($params);

    $stream->assertWritten("TAG1 UID SEARCH {$expected}\r\n");
})->with([
    [['CHARSET', 'ISO-8859-1', 'SUBJECT', CommandArgument::literal("caf\xe9")], 'CHARSET ISO-8859-1 SUBJECT {4}'],
    [['SUBJECT', CommandArgument::literal('café')], 'SUBJECT {5}'],
]);

test('search', function () {
    $stream = new FakeStream;
    $stream->open();

    $stream->feed([
        '* OK Welcome to IMAP',
        '* SEARCH 1 2 3',
        'TAG1 OK UID SEARCH completed',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');

    $response = $connection->search(['ALL']);
    $stream->assertWritten('TAG1 UID SEARCH ALL');

    expect($response->type()->is('SEARCH'))->toBeTrue();
});

test('capability', function () {
    $stream = new FakeStream;
    $stream->open();

    $stream->feed([
        '* OK Welcome to IMAP',
        '* CAPABILITY IMAP4rev1 STARTTLS AUTH=PLAIN',
        'TAG1 OK CAPABILITY completed',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');

    $response = $connection->capability();

    $stream->assertWritten('TAG1 CAPABILITY');

    expect($response->type()->is('CAPABILITY'))->toBeTrue();
});

test('id with no parameters', function () {
    $stream = new FakeStream;
    $stream->open();

    $stream->feed([
        '* OK Welcome to IMAP',
        '* ID ("name" "Acme IMAP Server" "version" "2.0" "support_id" "true")',
        'TAG1 OK ID completed',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');

    $response = $connection->id();

    $stream->assertWritten('TAG1 ID NIL');

    expect($response->type()->is('ID'))->toBeTrue();
});

test('id with parameters', function () {
    $stream = new FakeStream;
    $stream->open();

    $stream->feed([
        '* OK Welcome to IMAP',
        '* ID ("name" "Acme IMAP Server" "version" "2.0" "support_id" "true")',
        'TAG1 OK ID completed',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');

    $response = $connection->id([
        'name' => 'Acme IMAP Server',
        'version' => '2.0',
        'support_id' => 'true',
    ]);

    $stream->assertWritten('TAG1 ID ("name" "Acme IMAP Server" "version" "2.0" "support_id" "true")');

    expect($response->type()->is('ID'))->toBeTrue();
});

test('id escapes special characters to prevent command injection', function () {
    $stream = new FakeStream;
    $stream->open();

    $stream->feed([
        '* OK Welcome to IMAP',
        '+ Ready',
        '* ID NIL',
        'TAG1 OK ID completed',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');

    $connection->id([
        'name' => 'Evil"Client',
        'version' => "1.0\r\nLOGOUT",
        'vendor' => 'Test\\Vendor',
    ]);

    $stream->assertWritten('TAG1 ID ("name" "Evil\\"Client" "version" {11}');
    $stream->assertWritten("1.0\r\nLOGOUT".' "vendor" "Test\\\\Vendor")');
});

test('expunge', function () {
    $stream = new FakeStream;
    $stream->open();

    $stream->feed([
        '* OK Welcome to IMAP',
        '* 1 EXPUNGE',
        'TAG1 OK EXPUNGE completed',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');

    $responses = $connection->expunge();

    $stream->assertWritten('TAG1 EXPUNGE');

    expect($responses->count())->toBeGreaterThan(0);
});

test('expunge messages by uid', function () {
    $stream = new FakeStream;
    $stream->open();

    $stream->feed([
        '* OK Welcome to IMAP',
        '* 1 EXPUNGE',
        'TAG1 OK UID EXPUNGE completed',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');

    $responses = $connection->expunge([1, 2, 3]);

    $stream->assertWritten('TAG1 UID EXPUNGE 1:3');

    expect($responses->count())->toBeGreaterThan(0);
});

test('noop', function () {
    $stream = new FakeStream;
    $stream->open();

    $stream->feed([
        '* OK Welcome to IMAP',
        'TAG1 OK NOOP completed',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');

    $response = $connection->noop();

    $stream->assertWritten('TAG1 NOOP');

    expect($response->successful())->toBeTrue();
});

test('idle', function () {
    $stream = new FakeStream;
    $stream->open();

    $stream->feed([
        '* OK Welcome to IMAP',
        '+ idling',
        'TAG1 OK IDLE completed',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');

    expect(iterator_to_array($connection->idle()->responses(30)))->toBeEmpty();

    $stream->assertWritten('TAG1 IDLE');
});

test('fetch', function () {
    $stream = new FakeStream;
    $stream->open();

    $stream->feed([
        '* OK Welcome to IMAP',
        '* 1 FETCH (UID 123 FLAGS (\\Seen))',
        'TAG1 OK UID FETCH completed',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');

    $responses = $connection->fetch(123, 'FLAGS');

    $stream->assertWritten('TAG1 UID FETCH 123 (FLAGS)');

    expect($responses)->toBeInstanceOf(FetchResult::class);
    expect($responses->messages()[0]->uid())->toBe(123);
    expect($responses->messages()[0]->flags())->toBe(['\\Seen']);
    expect($responses->vanished())->toBeEmpty();
    expect($responses->vanishedUids()->all())->toBe([]);
    expect($responses->responses())->toHaveCount(2);
});

test('fetch supports changed since with uid ranges', function () {
    $stream = new FakeStream;
    $stream->open();
    $stream->feed([
        '* OK Welcome to IMAP',
        '* 2 FETCH (UID 7 FLAGS (\\Seen) MODSEQ (43))',
        'TAG1 OK FETCH completed',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');

    $result = $connection->fetch('1:*', 'FLAGS', modifiers: new ChangedSince(42));

    $stream->assertWritten('TAG1 UID FETCH 1:* (FLAGS) (CHANGEDSINCE 42)');
    expect($result)->toBeInstanceOf(FetchResult::class);
    expect($result->messages()[0]->modSequence())->toBe(43);
    expect($result->vanishedUids()->all())->toBe([]);
});

test('fetch supports changed since with message numbers and a zero checkpoint', function () {
    $stream = new FakeStream;
    $stream->open();
    $stream->feed([
        '* OK Welcome to IMAP',
        '* 2 FETCH (FLAGS (\\Seen) MODSEQ (43))',
        'TAG1 OK FETCH completed',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');

    $result = $connection->fetch([1, 2], 'FLAGS', identifier: ImapIdentifier::MessageNumber, modifiers: new ChangedSince(0));

    $stream->assertWritten('TAG1 FETCH 1:2 (FLAGS) (CHANGEDSINCE 0)');
    expect($result->messages())->toHaveCount(1);
    expect($result->messages()[0]->flags())->toBe(['\\Seen']);
    expect($result->messages()[0]->modSequence())->toBe(43);
});

test('fetch preserves raw responses while filtering unsolicited message data', function () {
    $stream = new FakeStream;
    $stream->open();
    $stream->feed([
        '* OK Welcome to IMAP',
        '* 4 EXISTS',
        '* 2 FETCH (FLAGS (\\Seen))',
        '* 3 FETCH (UID 7 FLAGS () MODSEQ (43))',
        '* VANISHED (EARLIER) 1:2',
        '* VANISHED 2,4,99',
        'TAG1 OK FETCH completed',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');

    $result = $connection->fetch([1, 2, 4, 7], 'FLAGS', modifiers: new ChangedSince(42, vanished: true));

    expect($result->messages())->toHaveCount(1);
    expect($result->messages()[0]->uid())->toBe(7);
    expect($result->vanished())->toHaveCount(2);
    expect($result->vanished()[0]->earlier())->toBeTrue();
    expect($result->vanished()[1]->earlier())->toBeFalse();
    expect($result->vanishedUids()->all())->toBe([1, 2, 4]);
    expect($result->responses()->contains(fn (Response $response) => (string) $response === '* VANISHED 2,4,99'))->toBeTrue();
    expect($result->responses())->toHaveCount(6);
    expect((string) $result->responses()->untagged()->first())->toBe('* 4 EXISTS');
});

test('fetch can return vanished uids without fetched messages', function () {
    $stream = new FakeStream;
    $stream->open();
    $stream->feed([
        '* OK Welcome to IMAP',
        '* VANISHED (EARLIER) 1:2',
        'TAG1 OK FETCH completed',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');

    $result = $connection->fetch([1, 2], 'FLAGS', modifiers: new ChangedSince(42, vanished: true));

    expect($result->messages())->toBeEmpty();
    expect($result->vanishedUids()->all())->toBe([1, 2]);
});

test('fetch combines custom modifiers into one modifier list', function () {
    $stream = new FakeStream;
    $stream->open();
    $stream->feed([
        '* OK Welcome to IMAP',
        'TAG1 OK FETCH completed',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');

    $custom = new class implements ModifierInterface
    {
        public function toImap(ImapIdentifier $identifier): string
        {
            return 'X-CUSTOM';
        }
    };

    $result = $connection->fetch([1, 2], 'FLAGS', ImapIdentifier::Uid, new ChangedSince(42), $custom);

    $stream->assertWritten('TAG1 UID FETCH 1:2 (FLAGS) (CHANGEDSINCE 42 X-CUSTOM)');
    expect($result->messages())->toBeEmpty();
    expect($result->vanishedUids()->all())->toBe([]);
});

test('fetch throws when the server rejects a modifier', function () {
    $stream = new FakeStream;
    $stream->open();
    $stream->feed([
        '* OK Welcome to IMAP',
        'TAG1 BAD Unsupported FETCH modifier',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');

    expect(fn () => $connection->fetch(1, 'FLAGS', modifiers: new ChangedSince(42)))
        ->toThrow(ImapCommandException::class);
});

test('fetch intersects huge vanished ranges before expanding uids', function (string $set, array $expected) {
    $connection = ImapConnection::fake([
        '* OK Welcome', '* VANISHED (EARLIER) 1:4294967294', 'TAG1 OK FETCH completed',
    ]);
    $connection->connect('localhost');

    $result = $connection->fetch($set, 'FLAGS', modifiers: new ChangedSince(42, vanished: true));

    expect($result->vanishedUids()->all())->toBe($expected);
    expect($result->vanishedUids()->all())->toBe($expected);
    expect($result->vanished())->toHaveCount($expected ? 1 : 0);
    if ($expected) {
        expect($result->vanished()->first()->earlier())->toBeTrue();
        expect($result->vanished()->forMessageSet('4294967294')->first()->uids()->all())->toBe([4294967294]);
    }
    expect((string) $result->responses()->vanished()->first())->toBe('* VANISHED (EARLIER) 1:4294967294');
    $connection->disconnect();
})->with([
    'no overlap' => ['4294967295', []],
    'overlap at the far end' => ['4294967293:4294967295', [4294967293, 4294967294]],
]);

test('login literal rejection does not expose credentials in exceptions', function (string $username, string $password, array $responses) {
    $connection = ImapConnection::fake(['* OK Welcome', ...$responses]);
    $connection->connect('localhost');

    try {
        $connection->login($username, $password);
        fail('The literal must be rejected.');
    } catch (ImapCommandException $exception) {
        expect($exception->getMessage())->not->toContain($username, $password);
        expect((string) $exception->command())->not->toContain($username, $password);
        expect($exception->getMessage())->toContain('[redacted]');
    } finally {
        $connection->disconnect();
    }
})->with([
    'username literal' => ['usér', 'sëcret', ['TAG1 NO Literal rejected']],
    'password literal' => ['username', 'sëcret', ['TAG1 NO Literal rejected']],
    'second literal' => ['usér', 'sëcret', ['+ Send username', 'TAG1 NO Literal rejected']],
]);
