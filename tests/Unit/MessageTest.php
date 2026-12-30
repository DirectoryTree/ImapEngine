<?php

use DirectoryTree\Imap\Connection\ImapConnection;
use DirectoryTree\Imap\Connection\Streams\FakeStream;
use DirectoryTree\Imap\Exceptions\ImapCapabilityException;
use DirectoryTree\Imap\FetchedMessageData;
use DirectoryTree\ImapEngine\Enums\ImapFlag;
use DirectoryTree\ImapEngine\Folder;
use DirectoryTree\ImapEngine\Mailbox;
use DirectoryTree\ImapEngine\Message;

test('it moves message using MOVE when capable and returns the new UID', function () {
    $mailbox = Mailbox::make([
        'username' => 'foo',
        'password' => 'bar',
    ]);

    $mailbox->connect(ImapConnection::fake([
        '* OK [CAPABILITY IMAP4rev1] Welcome to IMAP',
        'TAG1 OK Logged in',
        '* CAPABILITY IMAP4rev1 STARTTLS MOVE AUTH=PLAIN',
        'TAG2 OK CAPABILITY completed',
        'TAG3 OK SELECT completed',
        'TAG4 OK [COPYUID 1234567890 1 42] MOVE completed',
    ]));

    $folder = new Folder($mailbox, 'INBOX', [], '/');

    $message = new Message($folder, new FetchedMessageData([
        'UID' => 1,
        'FLAGS' => [],
        'BODY[HEADER]' => 'header',
        'BODY[TEXT]' => 'body',
    ]));

    $newUid = $message->move('INBOX.Sent');

    expect($newUid)->toBe(42);
});

test('move reads the destination UID sent before the expunge', function () {
    $connection = ImapConnection::fake([
        '* OK [CAPABILITY IMAP4rev1] Welcome', 'TAG1 OK Logged in',
        '* CAPABILITY IMAP4rev1 MOVE UIDPLUS', 'TAG2 OK CAPABILITY completed',
        'TAG3 OK SELECT completed',
        '* OK [ALERT] Mailbox almost full',
        '* Ok [CopyUid 777 7 42] Moved UIDs',
        '* 3 EXPUNGE',
        'TAG4 OK MOVE completed',
    ]);
    $mailbox = Mailbox::make();
    $mailbox->connect($connection);
    $message = new Message(new Folder($mailbox, 'INBOX'), new FetchedMessageData(['UID' => 7]));

    expect($message->move('Archive'))->toBe(42);
    $connection->stream()->assertWritten('TAG4 UID MOVE 7 "Archive"');
    $connection->disconnect();
});

test('move returns null when the server omits COPYUID', function () {
    $connection = ImapConnection::fake([
        '* OK [CAPABILITY IMAP4rev1] Welcome', 'TAG1 OK Logged in',
        '* CAPABILITY IMAP4rev1 MOVE', 'TAG2 OK CAPABILITY completed',
        'TAG3 OK SELECT completed',
        '* 3 EXPUNGE',
        'TAG4 OK [X-OTHER 777 7 42] MOVE completed',
    ]);
    $mailbox = Mailbox::make();
    $mailbox->connect($connection);
    $message = new Message(new Folder($mailbox, 'INBOX'), new FetchedMessageData(['UID' => 7]));

    expect($message->move('Archive'))->toBeNull();
    $connection->disconnect();
});

test('it copies and then deletes message using UIDPLUS when incapable of MOVE and returns the new UID', function () {
    $mailbox = Mailbox::make([
        'username' => 'foo',
        'password' => 'bar',
    ]);

    $mailbox->connect(ImapConnection::fake([
        '* OK [CAPABILITY IMAP4rev1] Welcome to IMAP',
        'TAG1 OK Logged in',
        '* CAPABILITY IMAP4rev1 STARTTLS UIDPLUS AUTH=PLAIN',
        'TAG2 OK CAPABILITY completed',
        'TAG3 OK SELECT completed',
        'TAG4 OK [COPYUID 1234567890 1 123] COPY completed',
        'TAG5 OK STORE completed',
    ]));

    $folder = new Folder($mailbox, 'INBOX', [], '/');

    $message = new Message($folder, new FetchedMessageData([
        'UID' => 1,
        'FLAGS' => [],
        'BODY[HEADER]' => 'header',
        'BODY[TEXT]' => 'body',
    ]));

    $newUid = $message->move('INBOX.Équipe & RH');

    expect($newUid)->toBe(123);
    $mailbox->connection()->stream()->assertWritten('TAG4 UID COPY 1 "INBOX.&AMk-quipe &- RH"');
});

test('it only expunges the deleted message', function () {
    $mailbox = Mailbox::make([
        'username' => 'foo',
        'password' => 'bar',
    ]);

    $stream = new FakeStream;

    $stream->feed([
        '* OK [CAPABILITY IMAP4rev1] Welcome to IMAP',
        'TAG1 OK Logged in',
        '* CAPABILITY IMAP4rev1 UIDPLUS',
        'TAG2 OK CAPABILITY completed',
        'TAG3 OK SELECT completed',
        'TAG4 OK STORE completed',
        'TAG5 OK UID EXPUNGE completed',
    ]);

    $connection = new ImapConnection($stream);

    $mailbox->connect($connection);

    $folder = new Folder($mailbox, 'INBOX', [], '/');

    $message = new Message($folder, new FetchedMessageData([
        'UID' => 42,
        'FLAGS' => [],
        'BODY[HEADER]' => 'header',
        'BODY[TEXT]' => 'body',
    ]));

    $message->delete(expunge: true);

    $stream->assertWritten('TAG3 SELECT "INBOX"');
    $stream->assertWritten('TAG4 UID STORE 42 +FLAGS (\Deleted)');
    $stream->assertWritten('TAG5 UID EXPUNGE 42');
});

test('deleting with expunge leaves the message untouched when UIDPLUS is unavailable', function () {
    $connection = ImapConnection::fake([
        '* OK [CAPABILITY IMAP4rev1] Welcome', 'TAG1 OK Logged in',
        '* CAPABILITY IMAP4rev1', 'TAG2 OK CAPABILITY completed',
    ]);
    $mailbox = new Mailbox;
    $mailbox->connect($connection);
    $message = new Message(new Folder($mailbox, 'INBOX'), new FetchedMessageData(['UID' => 42]));

    expect(fn () => $message->delete(expunge: true))->toThrow(ImapCapabilityException::class, 'UIDPLUS');
    expect($message->isDeleted())->toBeFalse();
    $connection->stream()->assertNotWritten('STORE');
    $connection->stream()->assertNotWritten('EXPUNGE');
    $connection->disconnect();
});

test('it throws exception when server does not support MOVE or UIDPLUS capabilities', function () {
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

    $folder = new Folder($mailbox, 'INBOX', [], '/');

    $message = new Message($folder, new FetchedMessageData([
        'UID' => 1,
        'FLAGS' => [],
        'BODY[HEADER]' => 'header',
        'BODY[TEXT]' => 'body',
    ]));

    $message->move('INBOX.Sent');
})->throws(ImapCapabilityException::class);

test('it can mark and unmark a message as flagged', function () {
    $mailbox = Mailbox::make([
        'username' => 'foo',
        'password' => 'bar',
    ]);

    $mailbox->connect(ImapConnection::fake([
        '* OK [CAPABILITY IMAP4rev1] Welcome to IMAP',
        'TAG1 OK Logged in',
        'TAG2 OK SELECT completed',
        'TAG3 OK STORE completed',
        'TAG4 OK STORE completed',
    ]));

    $folder = new Folder($mailbox, 'INBOX', [], '/');

    $message = new Message($folder, new FetchedMessageData([
        'UID' => 1,
        'FLAGS' => [],
        'BODY[HEADER]' => 'header',
        'BODY[TEXT]' => 'body',
    ]));

    expect($message->isFlagged())->toBeFalse();
    expect($message->flags())->not->toContain('\\Flagged');

    $message->markFlagged();

    expect($message->isFlagged())->toBeTrue();
    expect($message->flags())->toContain('\\Flagged');
    expect($message->hasFlag(ImapFlag::Flagged))->toBeTrue();

    $message->unmarkFlagged();

    expect($message->isFlagged())->toBeFalse();
    expect($message->flags())->not->toContain('\\Flagged');
    expect($message->hasFlag(ImapFlag::Flagged))->toBeFalse();
});

test('it retains the latest flags and modification sequence returned by STORE', function (): void {
    $mailbox = Mailbox::make([
        'username' => 'foo',
        'password' => 'bar',
    ]);

    $mailbox->connect(ImapConnection::fake([
        '* OK [CAPABILITY IMAP4rev1] Welcome to IMAP',
        'TAG1 OK Logged in',
        'TAG2 OK SELECT completed',
        '* 1 FETCH (UID 1 FLAGS (\\Seen) MODSEQ (43))',
        '* 1 FETCH (UID 1 FLAGS (\\Seen \\Flagged) MODSEQ (44))',
        'TAG3 OK STORE completed',
    ]));

    $folder = new Folder($mailbox, 'INBOX', [], '/');

    $message = new Message($folder, new FetchedMessageData([
        'UID' => 1,
        'FLAGS' => [],
        'MODSEQ' => [42],
        'BODY[HEADER]' => 'Subject: Weekly report',
    ]));

    $parsed = $message->parse();
    $message->markFlagged();

    expect($message->flags())->toBe(['\\Seen', '\\Flagged']);
    expect($message->modSequence())->toBe(44);
    expect($message->parse())->toBe($parsed);
});

test('it applies flag changes locally only when STORE omits flags', function (string $update, array $expected): void {
    $mailbox = Mailbox::make();
    $mailbox->connect(ImapConnection::fake([
        '* PREAUTH Ready', 'TAG1 OK SELECT completed',
        $update, 'TAG2 OK STORE completed',
    ]));

    $message = new Message($mailbox->inbox(), new FetchedMessageData([
        'UID' => 7,
        'FLAGS' => ['\\Seen', '\\Flagged'],
    ]));

    $message->unmarkFlagged();

    expect($message->flags())->toBe($expected);
    expect($message->modSequence())->toBe(44);
})->with([
    'omitted flags' => ['* 1 FETCH (UID 7 MODSEQ (44))', ['\\Seen']],
    'empty flags' => ['* 1 FETCH (UID 7 FLAGS () MODSEQ (44))', []],
]);

test('it can determine if two messages are the same', function () {
    $mailbox = Mailbox::make([
        'username' => 'foo',
        'password' => 'bar',
    ]);

    $mailbox->connect(ImapConnection::fake([
        '* OK [CAPABILITY IMAP4rev1] Welcome to IMAP',
        'TAG1 OK Logged in',
    ]));

    $folder1 = new Folder($mailbox, 'INBOX', [], '/');
    $folder2 = new Folder($mailbox, 'INBOX.Sent', [], '/');

    // Create messages with different properties
    $message1 = new Message($folder1, new FetchedMessageData([
        'UID' => 1,
        'FLAGS' => [],
        'BODY[HEADER]' => 'header1',
        'BODY[TEXT]' => 'body1',
    ]));
    $message2 = new Message($folder1, new FetchedMessageData([
        'UID' => 1,
        'FLAGS' => [],
        'BODY[HEADER]' => 'header1',
        'BODY[TEXT]' => 'body1',
    ])); // Same as message1
    $message3 = new Message($folder1, new FetchedMessageData([
        'UID' => 2,
        'FLAGS' => [],
        'BODY[HEADER]' => 'header1',
        'BODY[TEXT]' => 'body1',
    ])); // Different UID
    $message4 = new Message($folder2, new FetchedMessageData([
        'UID' => 1,
        'FLAGS' => [],
        'BODY[HEADER]' => 'header1',
        'BODY[TEXT]' => 'body1',
    ])); // Different folder
    $message5 = new Message($folder1, new FetchedMessageData([
        'UID' => 1,
        'FLAGS' => [],
        'BODY[HEADER]' => 'header2',
        'BODY[TEXT]' => 'body1',
    ])); // Different header
    $message6 = new Message($folder1, new FetchedMessageData([
        'UID' => 1,
        'FLAGS' => [],
        'BODY[HEADER]' => 'header1',
        'BODY[TEXT]' => 'body2',
    ])); // Different body

    // Same message
    expect($message1->is($message2))->toBeTrue();

    // Different header
    expect($message1->is($message5))->toBeTrue();

    // Different body
    expect($message1->is($message6))->toBeTrue();

    // Different UID
    expect($message1->is($message3))->toBeFalse();

    // Different folder
    expect($message1->is($message4))->toBeFalse();
});

test('it serializes and unserializes the message correctly', function () {
    $mailbox = Mailbox::make([
        'username' => 'foo',
        'password' => 'bar',
    ]);

    $mailbox->connect(ImapConnection::fake([
        '* OK [CAPABILITY IMAP4rev1] Welcome to IMAP',
        'TAG1 OK Logged in',
    ]));

    $folder = new Folder($mailbox, 'INBOX', [], '/');

    $originalMessage = new Message($folder, new FetchedMessageData([
        'UID' => 123,
        'FLAGS' => ['\\Seen', '\\Flagged'],
        'BODY[HEADER]' => 'From: test@example.com',
        'BODY[TEXT]' => 'This is the message body content',
        'RFC822.SIZE' => 1024,
    ]));

    $serialized = serialize($originalMessage);
    $unserializedMessage = unserialize($serialized);

    expect($unserializedMessage->uid())->toBe(123);
    expect($unserializedMessage->flags())->toBe(['\\Seen', '\\Flagged']);
    expect($unserializedMessage->head())->toBe('From: test@example.com');
    expect($unserializedMessage->body())->toBe('This is the message body content');
    expect($unserializedMessage->size())->toBe(1024);
});

test('it fetches text content from body structure when body is not loaded', function () {
    $mailbox = Mailbox::make([
        'username' => 'foo',
        'password' => 'bar',
    ]);

    $mailbox->connect(ImapConnection::fake([
        '* OK [CAPABILITY IMAP4rev1] Welcome to IMAP',
        'TAG1 OK Logged in',
        'TAG2 OK SELECT completed',
        '* 1 FETCH (UID 1 BODY[1] {12}',
        'Hello World!',
        ')',
        'TAG3 OK FETCH completed',
    ]));

    $folder = new Folder($mailbox, 'INBOX', [], '/');

    $bodyStructureData = parseBodyStructureResponse(
        '* 1 FETCH (BODYSTRUCTURE ("text" "plain" ("charset" "utf-8") NIL NIL "7bit" 12 1 NIL NIL NIL) UID 1)'
    );

    $message = new Message($folder, new FetchedMessageData([
        'UID' => 1,
        'FLAGS' => [],
        'BODY[HEADER]' => 'From: test@example.com',
        'BODYSTRUCTURE' => $bodyStructureData,
    ]));

    expect($message->hasBody())->toBeFalse();
    expect($message->hasBodyStructure())->toBeTrue();
    expect($message->text(fetch: true))->toBe('Hello World!');
});

test('it fetches html content from body structure when body is not loaded', function () {
    $mailbox = Mailbox::make([
        'username' => 'foo',
        'password' => 'bar',
    ]);

    $mailbox->connect(ImapConnection::fake([
        '* OK [CAPABILITY IMAP4rev1] Welcome to IMAP',
        'TAG1 OK Logged in',
        'TAG2 OK SELECT completed',
        '* 1 FETCH (UID 1 BODY[1] {21}',
        '<p>Hello World!</p>',
        ')',
        'TAG3 OK FETCH completed',
    ]));

    $folder = new Folder($mailbox, 'INBOX', [], '/');

    $bodyStructureData = parseBodyStructureResponse(
        '* 1 FETCH (BODYSTRUCTURE ("text" "html" ("charset" "utf-8") NIL NIL "7bit" 19 1 NIL NIL NIL) UID 1)'
    );

    $message = new Message($folder, new FetchedMessageData([
        'UID' => 1,
        'FLAGS' => [],
        'BODY[HEADER]' => 'From: test@example.com',
        'BODYSTRUCTURE' => $bodyStructureData,
    ]));

    expect($message->hasBody())->toBeFalse();
    expect($message->hasBodyStructure())->toBeTrue();
    expect($message->html(fetch: true))->toBe('<p>Hello World!</p>');
});

test('it decodes base64 encoded content when lazy loading', function () {
    $mailbox = Mailbox::make([
        'username' => 'foo',
        'password' => 'bar',
    ]);

    $encodedContent = base64_encode('Hello World!');

    $mailbox->connect(ImapConnection::fake([
        '* OK [CAPABILITY IMAP4rev1] Welcome to IMAP',
        'TAG1 OK Logged in',
        'TAG2 OK SELECT completed',
        '* 1 FETCH (UID 1 BODY[1] {'.(strlen($encodedContent) + 2).'}',
        $encodedContent,
        ')',
        'TAG3 OK FETCH completed',
    ]));

    $folder = new Folder($mailbox, 'INBOX', [], '/');

    $bodyStructureData = parseBodyStructureResponse(
        '* 1 FETCH (BODYSTRUCTURE ("text" "plain" ("charset" "utf-8") NIL NIL "base64" 16 1 NIL NIL NIL) UID 1)'
    );

    $message = new Message($folder, new FetchedMessageData([
        'UID' => 1,
        'FLAGS' => [],
        'BODY[HEADER]' => 'From: test@example.com',
        'BODYSTRUCTURE' => $bodyStructureData,
    ]));

    expect($message->text(fetch: true))->toBe('Hello World!');
});

test('it decodes quoted-printable encoded content when lazy loading', function () {
    $mailbox = Mailbox::make([
        'username' => 'foo',
        'password' => 'bar',
    ]);

    $encodedContent = 'Hello=20World!';

    $mailbox->connect(ImapConnection::fake([
        '* OK [CAPABILITY IMAP4rev1] Welcome to IMAP',
        'TAG1 OK Logged in',
        'TAG2 OK SELECT completed',
        '* 1 FETCH (UID 1 BODY[1] {'.(strlen($encodedContent) + 2).'}',
        $encodedContent,
        ')',
        'TAG3 OK FETCH completed',
    ]));

    $folder = new Folder($mailbox, 'INBOX', [], '/');

    $bodyStructureData = parseBodyStructureResponse(
        '* 1 FETCH (BODYSTRUCTURE ("text" "plain" ("charset" "utf-8") NIL NIL "quoted-printable" 14 1 NIL NIL NIL) UID 1)'
    );

    $message = new Message($folder, new FetchedMessageData([
        'UID' => 1,
        'FLAGS' => [],
        'BODY[HEADER]' => 'From: test@example.com',
        'BODYSTRUCTURE' => $bodyStructureData,
    ]));

    expect($message->text(fetch: true))->toBe('Hello World!');
});

test('it converts charset to utf-8 when lazy loading', function () {
    $mailbox = Mailbox::make([
        'username' => 'foo',
        'password' => 'bar',
    ]);

    // ISO-8859-1 encoded content with special character
    $originalContent = 'Café';
    $encodedContent = mb_convert_encoding($originalContent, 'ISO-8859-1', 'UTF-8');

    $mailbox->connect(ImapConnection::fake([
        '* OK [CAPABILITY IMAP4rev1] Welcome to IMAP',
        'TAG1 OK Logged in',
        'TAG2 OK SELECT completed',
        '* 1 FETCH (UID 1 BODY[1] {'.(strlen($encodedContent) + 2).'}',
        $encodedContent,
        ')',
        'TAG3 OK FETCH completed',
    ]));

    $folder = new Folder($mailbox, 'INBOX', [], '/');

    $bodyStructureData = parseBodyStructureResponse(
        '* 1 FETCH (BODYSTRUCTURE ("text" "plain" ("charset" "iso-8859-1") NIL NIL "7bit" 5 1 NIL NIL NIL) UID 1)'
    );

    $message = new Message($folder, new FetchedMessageData([
        'UID' => 1,
        'FLAGS' => [],
        'BODY[HEADER]' => 'From: test@example.com',
        'BODYSTRUCTURE' => $bodyStructureData,
    ]));

    expect($message->text(fetch: true))->toBe($originalContent);
});

test('it uses parsed body when body is already loaded', function () {
    $mailbox = Mailbox::make([
        'username' => 'foo',
        'password' => 'bar',
    ]);

    $mailbox->connect(ImapConnection::fake([
        '* OK [CAPABILITY IMAP4rev1] Welcome to IMAP',
        'TAG1 OK Logged in',
    ]));

    $folder = new Folder($mailbox, 'INBOX', [], '/');

    $head = <<<'HEAD'
From: test@example.com
To: recipient@example.com
Subject: Test
MIME-Version: 1.0
Content-Type: text/plain; charset="UTF-8"
HEAD;

    $body = 'Hello from parsed body!';

    $message = new Message($folder, new FetchedMessageData([
        'UID' => 1,
        'FLAGS' => [],
        'BODY[HEADER]' => $head,
        'BODY[TEXT]' => $body,
    ]));

    expect($message->hasBody())->toBeTrue();
    expect($message->text())->toBe('Hello from parsed body!');
});

test('it fetches text from multipart message body structure', function () {
    $mailbox = Mailbox::make([
        'username' => 'foo',
        'password' => 'bar',
    ]);

    $mailbox->connect(ImapConnection::fake([
        '* OK [CAPABILITY IMAP4rev1] Welcome to IMAP',
        'TAG1 OK Logged in',
        'TAG2 OK SELECT completed',
        '* 1 FETCH (UID 1 BODY[1] {14}',
        'Hello World!',
        ')',
        'TAG3 OK FETCH completed',
    ]));

    $folder = new Folder($mailbox, 'INBOX', [], '/');

    // Multipart alternative with text/plain at part 1 and text/html at part 2
    $bodyStructureData = parseBodyStructureResponse(
        '* 1 FETCH (BODYSTRUCTURE (("text" "plain" ("charset" "utf-8") NIL NIL "7bit" 12 1 NIL NIL NIL) ("text" "html" ("charset" "utf-8") NIL NIL "7bit" 24 1 NIL NIL NIL) "alternative" ("boundary" "abc") NIL NIL) UID 1)'
    );

    $message = new Message($folder, new FetchedMessageData([
        'UID' => 1,
        'FLAGS' => [],
        'BODY[HEADER]' => 'From: test@example.com',
        'BODYSTRUCTURE' => $bodyStructureData,
    ]));

    expect($message->hasBody())->toBeFalse();
    expect($message->hasBodyStructure())->toBeTrue();
    expect($message->text(fetch: true))->toBe('Hello World!');
});

test('it fetches html from multipart message body structure', function () {
    $mailbox = Mailbox::make([
        'username' => 'foo',
        'password' => 'bar',
    ]);

    $mailbox->connect(ImapConnection::fake([
        '* OK [CAPABILITY IMAP4rev1] Welcome to IMAP',
        'TAG1 OK Logged in',
        'TAG2 OK SELECT completed',
        '* 1 FETCH (UID 1 BODY[2] {21}',
        '<p>Hello World!</p>',
        ')',
        'TAG3 OK FETCH completed',
    ]));

    $folder = new Folder($mailbox, 'INBOX', [], '/');

    // Multipart alternative with text/plain at part 1 and text/html at part 2
    $bodyStructureData = parseBodyStructureResponse(
        '* 1 FETCH (BODYSTRUCTURE (("text" "plain" ("charset" "utf-8") NIL NIL "7bit" 12 1 NIL NIL NIL) ("text" "html" ("charset" "utf-8") NIL NIL "7bit" 19 1 NIL NIL NIL) "alternative" ("boundary" "abc") NIL NIL) UID 1)'
    );

    $message = new Message($folder, new FetchedMessageData([
        'UID' => 1,
        'FLAGS' => [],
        'BODY[HEADER]' => 'From: test@example.com',
        'BODYSTRUCTURE' => $bodyStructureData,
    ]));

    expect($message->html(fetch: true))->toBe('<p>Hello World!</p>');
});

test('it fetches body structure automatically when not preloaded', function () {
    $mailbox = Mailbox::make([
        'username' => 'foo',
        'password' => 'bar',
    ]);

    // This simulates a message fetched without its body structure, then accessing text().
    // The server will respond with: 1) body structure fetch, 2) body part fetch
    $mailbox->connect(ImapConnection::fake([
        '* OK [CAPABILITY IMAP4rev1] Welcome to IMAP',
        'TAG1 OK Logged in',
        'TAG2 OK SELECT completed',
        // Response for BODYSTRUCTURE fetch
        '* 1 FETCH (UID 1 BODYSTRUCTURE ("text" "plain" ("charset" "utf-8") NIL NIL "7bit" 12 1 NIL NIL NIL))',
        'TAG3 OK FETCH completed',
        // Response for BODY[1] fetch
        '* 1 FETCH (UID 1 BODY[1] {14}',
        'Hello World!',
        ')',
        'TAG4 OK FETCH completed',
    ]));

    $folder = new Folder($mailbox, 'INBOX', [], '/');

    // Message created without body structure data.
    $message = new Message($folder, new FetchedMessageData([
        'UID' => 1,
        'FLAGS' => [],
        'BODY[HEADER]' => 'From: test@example.com',
    ]));

    expect($message->hasBody())->toBeFalse();
    expect($message->hasBodyStructure())->toBeFalse();

    // This should automatically fetch body structure, then fetch and decode the text part
    expect($message->text(fetch: true))->toBe('Hello World!');
});

test('it fetches body structure automatically for html when not preloaded', function () {
    $mailbox = Mailbox::make([
        'username' => 'foo',
        'password' => 'bar',
    ]);

    $mailbox->connect(ImapConnection::fake([
        '* OK [CAPABILITY IMAP4rev1] Welcome to IMAP',
        'TAG1 OK Logged in',
        'TAG2 OK SELECT completed',
        // Response for BODYSTRUCTURE fetch
        '* 1 FETCH (UID 1 BODYSTRUCTURE ("text" "html" ("charset" "utf-8") NIL NIL "7bit" 19 1 NIL NIL NIL))',
        'TAG3 OK FETCH completed',
        // Response for BODY[1] fetch
        '* 1 FETCH (UID 1 BODY[1] {21}',
        '<p>Hello World!</p>',
        ')',
        'TAG4 OK FETCH completed',
    ]));

    $folder = new Folder($mailbox, 'INBOX', [], '/');

    $message = new Message($folder, new FetchedMessageData([
        'UID' => 1,
        'FLAGS' => [],
        'BODY[HEADER]' => 'From: test@example.com',
    ]));

    expect($message->hasBodyStructure())->toBeFalse();
    expect($message->html(fetch: true))->toBe('<p>Hello World!</p>');
});

test('it fetches attachments from body structure', function () {
    $mailbox = Mailbox::make([
        'username' => 'foo',
        'password' => 'bar',
    ]);

    $encodedContent = base64_encode('Hello World!');

    $mailbox->connect(ImapConnection::fake([
        '* OK [CAPABILITY IMAP4rev1] Welcome to IMAP',
        'TAG1 OK Logged in',
        'TAG2 OK Selected',
        '* 1 FETCH (UID 1 BODY[2]<0> {'.(strlen($encodedContent) + 2).'}',
        $encodedContent,
        ')',
        'TAG3 OK FETCH completed',
    ]));

    $folder = new Folder($mailbox, 'INBOX', [], '/');

    // Multipart mixed with text/plain at part 1 and PDF attachment at part 2
    $bodyStructureData = parseBodyStructureResponse(
        '* 1 FETCH (BODYSTRUCTURE (("text" "plain" ("charset" "utf-8") NIL NIL "7bit" 100 5 NIL NIL NIL) ("application" "pdf" ("name" "document.pdf") NIL NIL "base64" 5000 NIL ("attachment" ("filename" "document.pdf")) NIL NIL) "mixed" ("boundary" "abc") NIL NIL) UID 1)'
    );

    $message = new Message($folder, new FetchedMessageData([
        'UID' => 1,
        'FLAGS' => [],
        'BODY[HEADER]' => 'From: test@example.com',
        'BODYSTRUCTURE' => $bodyStructureData,
    ]));

    expect($message->hasBody())->toBeFalse();
    expect($message->hasBodyStructure())->toBeTrue();

    $attachments = $message->attachments(fetch: true);

    expect($attachments)->toHaveCount(1);
    expect($attachments[0]->filename())->toBe('document.pdf');
    expect($attachments[0]->contentType())->toBe('application/pdf');
    expect($attachments[0]->contentDisposition())->toBe('attachment');

    // Content is fetched lazily when contents() is called
    expect($attachments[0]->contents())->toBe('Hello World!');
});

test('it fetches a numbered multipart attachment as a single section', function (): void {
    $contents = "--inner\r\nContent-Type: text/plain\r\n\r\nHello\r\n--inner--\r\n";
    $connection = ImapConnection::fake([
        '* PREAUTH [CAPABILITY IMAP4rev1] Ready',
        'TAG1 OK SELECT completed',
        '* 1 FETCH (UID 7 BODY[2]<0> {'.strlen($contents).'}',
        $contents.')',
        'TAG2 OK FETCH completed',
    ]);
    $mailbox = Mailbox::make();
    $mailbox->connect($connection);
    $message = new Message($mailbox->inbox(), new FetchedMessageData([
        'UID' => 7,
        'BODYSTRUCTURE' => parseBodyStructureResponse(
            '* 1 FETCH (BODYSTRUCTURE (("text" "plain" NIL NIL NIL "7bit" 10 1) (("text" "plain" NIL NIL NIL "7bit" 5 1) "mixed" ("boundary" "inner") ("attachment" ("filename" "report.mime"))) "mixed" ("boundary" "outer")) UID 7)'
        ),
    ]));

    $structure = $message->bodyStructure();
    expect($structure->attachments())->toBe([$structure->find('2')]);
    expect($structure->hasAttachments())->toBeTrue();
    expect($structure->flatten())->toBe([$structure->find('1'), $structure->find('2.1')]);

    $attachments = $message->attachments(fetch: true);

    expect($attachments)->toHaveCount(1);
    expect($attachments[0]->filename())->toBe('report.mime');
    expect($attachments[0]->contentType())->toBe('multipart/mixed');
    $connection->stream()->assertNotWritten('UID FETCH');
    expect($attachments[0]->contents())->toBe($contents);
    $connection->stream()->assertWritten('BODY.PEEK[2]<0.65536>');
    $connection->disconnect();
});

test('it fetches attachments without a content disposition from body structure', function () {
    $mailbox = Mailbox::make([
        'username' => 'foo',
        'password' => 'bar',
    ]);

    $folder = new Folder($mailbox, 'INBOX', [], '/');

    $bodyStructureData = parseBodyStructureResponse(
        '* 1 FETCH (BODYSTRUCTURE (("text" "plain" ("charset" "utf-8") NIL NIL "7bit" 100 5 NIL NIL NIL) ("application" "pdf" ("name" "document.pdf") NIL NIL "base64" 5000 NIL NIL NIL NIL) "mixed" ("boundary" "abc") NIL NIL) UID 1)'
    );

    $message = new Message($folder, new FetchedMessageData([
        'UID' => 1,
        'BODY[HEADER]' => 'From: test@example.com',
        'BODYSTRUCTURE' => $bodyStructureData,
    ]));

    $attachments = $message->attachments(fetch: true);

    expect($attachments)->toHaveCount(1);
    expect($attachments[0]->filename())->toBe('document.pdf');
    expect($attachments[0]->contentType())->toBe('application/pdf');
    expect($attachments[0]->contentDisposition())->toBeNull();
});

test('fetching the full text after reading the headers updates the parsed message', function () {
    $connection = ImapConnection::fake([
        '* OK [CAPABILITY IMAP4rev1] Welcome', 'TAG1 OK Logged in',
        'TAG2 OK SELECT completed',
        '* 1 FETCH (UID 7 BODY[TEXT] "Meeting at noon")',
        'TAG3 OK FETCH completed',
    ]);
    $mailbox = Mailbox::make();
    $mailbox->connect($connection);
    $message = new Message(new Folder($mailbox, 'INBOX'), new FetchedMessageData([
        'UID' => 7,
        'BODY[HEADER]' => 'Subject: Weekly report',
    ]));

    expect($message->subject())->toBe('Weekly report');
    expect($message->bodyPart('TEXT'))->toBe('Meeting at noon');
    expect($message->text())->toBe('Meeting at noon');
    expect($message->subject())->toBe('Weekly report');
    $connection->disconnect();
});

test('partial and identical body fetches reuse the parsed message', function () {
    $connection = ImapConnection::fake([
        '* OK [CAPABILITY IMAP4rev1] Welcome', 'TAG1 OK Logged in',
        'TAG2 OK SELECT completed',
        '* 1 FETCH (UID 7 BODY[TEXT]<0> "Meet")',
        'TAG3 OK FETCH completed',
        '* 1 FETCH (UID 7 BODY[TEXT] "Meeting at noon")',
        'TAG4 OK FETCH completed',
    ]);
    $mailbox = Mailbox::make();
    $mailbox->connect($connection);
    $message = new Message(new Folder($mailbox, 'INBOX'), new FetchedMessageData([
        'UID' => 7,
        'BODY[HEADER]' => 'Subject: Weekly report',
        'BODY[TEXT]' => 'Meeting at noon',
    ]));
    $parsed = $message->parse();

    expect($message->bodyPart('TEXT', length: 4))->toBe('Meet');
    expect($message->parse())->toBe($parsed);
    expect($message->bodyPart('TEXT', peek: false))->toBe('Meeting at noon');
    expect($message->parse())->toBe($parsed);
    $connection->disconnect();
});

test('it fetches headers from server', function () {
    $mailbox = Mailbox::make([
        'username' => 'foo',
        'password' => 'bar',
    ]);

    $headers = "Subject: Test Subject\r\nFrom: sender@example.com";

    $mailbox->connect(ImapConnection::fake([
        '* OK [CAPABILITY IMAP4rev1] Welcome to IMAP',
        'TAG1 OK Logged in',
        'TAG2 OK SELECT completed',
        '* 1 FETCH (UID 1 BODY[HEADER] {'.strlen($headers).'}',
        $headers,
        ')',
        'TAG3 OK FETCH completed',
    ]));

    $folder = new Folder($mailbox, 'INBOX', [], '/');

    // Create a message with just the UID - no headers or body
    $message = new Message($folder, new FetchedMessageData([
        'UID' => 1,
        'FLAGS' => [],
    ]));

    expect($message->hasHead())->toBeFalse();
    expect($message->hasBody())->toBeFalse();

    // Without lazy, returns null because message is empty
    expect($message->header('Subject'))->toBeNull();

    // With lazy, fetches headers from server
    $header = $message->header('Subject', fetch: true);

    expect($header)->not->toBeNull();
    expect($header->getValue())->toBe('Test Subject');
    expect($message->hasHead())->toBeTrue();
});
