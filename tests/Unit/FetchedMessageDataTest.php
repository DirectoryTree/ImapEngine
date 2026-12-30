<?php

use DirectoryTree\Imap\Connection\ImapConnection;
use DirectoryTree\Imap\Connection\ImapParser;
use DirectoryTree\Imap\Connection\ImapTokenizer;
use DirectoryTree\Imap\Connection\Responses\UntaggedResponse;
use DirectoryTree\Imap\Connection\Streams\FakeStream;
use DirectoryTree\Imap\Enums\ImapIdentifier;
use DirectoryTree\Imap\FetchedMessageData;
use DirectoryTree\ImapEngine\BodyStructure;
use DirectoryTree\ImapEngine\Folder;
use DirectoryTree\ImapEngine\Mailbox;
use DirectoryTree\ImapEngine\Message;
use DirectoryTree\ImapEngine\MessageData;
use DirectoryTree\ImapEngine\Testing\FakeMessage;

test('it creates a message from fetch response data', function () {
    $stream = new FakeStream;
    $stream->open();
    $stream->feed([
        '* 5 FETCH (UID 42 FLAGS (\\Seen) RFC822.SIZE 1024 BODY[HEADER] "Subject: Test" BODY[TEXT] "Hello world")',
    ]);

    $response = (new ImapParser(new ImapTokenizer($stream)))->next();

    expect($response)->toBeInstanceOf(UntaggedResponse::class);

    $data = FetchedMessageData::fromResponse($response);
    $message = new Message(new Folder(new Mailbox, 'INBOX'), $data);

    expect($data->sequenceNumber())->toBe(5);
    expect($data->uid())->toBe(42);
    expect($message->uid())->toBe(42);
    expect($message->flags())->toBe(['\\Seen']);
    expect($message->size())->toBe(1024);
    expect($message->head())->toBe('Subject: Test');
    expect($message->body())->toBe('Hello world');
});

test('real and fake messages preserve body bytes when assembling MIME contents', function (string $headers, string $body, string $expected): void {
    $fake = FakeMessage::make(7)->withHeaders($headers)->withBody($body);
    $message = new Message(new Folder(new Mailbox, 'INBOX'), $fake->data());

    foreach ([$message, $fake] as $source) {
        expect((string) $source)->toBe($expected);
        expect($source->text())->toBe($body);
    }
})->with([
    'header-like text' => ['', 'Subject: body', "\r\nSubject: body"],
    'zero' => ['Subject: Monday', '0', "Subject: Monday\r\n\r\n0"],
    'leading spaces' => ["Subject: Monday\r\n\r\n", '  Text', "Subject: Monday\r\n\r\n  Text"],
    'leading blank line' => ["Subject: Monday\n\n", "\nText", "Subject: Monday\n\n\nText"],
]);

test('it preserves standard and extension attributes without dedicated properties', function () {
    $stream = new FakeStream;
    $stream->open();
    $stream->feed('* 1 FETCH (UID 7 INTERNALDATE "02-Sep-2026 12:00:00 +0000" ENVELOPE (NIL "Subject" ((NIL NIL "steve" "example.com"))) EMAILID (M123) THREADID NIL X-CUSTOM ("Mixed Case" (NIL "NIL" 5)) RFC822.SIZE 0 MODSEQ (9223372036854775807))');

    $response = (new ImapParser(new ImapTokenizer($stream)))->next();
    $data = FetchedMessageData::fromResponse($response);

    expect($data->get('internaldate'))->toBe('02-Sep-2026 12:00:00 +0000');
    expect($data->get('ENVELOPE'))->toBe([null, 'Subject', [[null, null, 'steve', 'example.com']]]);
    expect($data->get('EMAILID'))->toBe(['M123']);
    expect($data->get('X-CUSTOM'))->toBe(['Mixed Case', [null, 'NIL', '5']]);
    expect($data->has('THREADID'))->toBeTrue();
    expect($data->get('THREADID', 'missing'))->toBeNull();
    expect($data->get('UNKNOWN', 'missing'))->toBe('missing');
    expect($data->get('uid'))->toBe(7);
    expect($data->get(MessageData::size()))->toBe(0);
    expect($data->get(MessageData::modSequence()))->toBe([9223372036854775807]);
    expect($data->size())->toBe(0);
    expect($data->modSequence())->toBe(9223372036854775807);
});

test('messages retain all fetched attributes through serialization', function () {
    $stream = new FakeStream;
    $stream->open();
    $stream->feed('* 1 FETCH (UID 7 FLAGS () BODY[1.2] "content" EMAILID (M123) THREADID NIL BODYSTRUCTURE ("text" "plain" NIL NIL NIL "7bit" 7 1))');

    $response = (new ImapParser(new ImapTokenizer($stream)))->next();
    $data = FetchedMessageData::fromResponse($response);
    $message = new Message(new Folder(new Mailbox, 'INBOX'), $data);
    $restored = unserialize(serialize($message));

    expect($message->data())->toBe($data);
    expect($restored->data()->get('BODY[1.2]'))->toBe('content');
    expect($restored->data()->get('EMAILID'))->toBe(['M123']);
    expect($restored->data()->has('THREADID'))->toBeTrue();
    expect($restored->hasBodyStructure())->toBeTrue();
    expect($restored->bodyStructure())->not->toBeNull();
    expect($restored->toArray())->toBe($data->toArray());
    expect(json_decode(json_encode($restored), true))->toBe($data->toArray());
});

test('queried body sections reach messages and are reused only for peeking', function () {
    $stream = new FakeStream;
    $stream->open();
    $stream->feed([
        '* OK [CAPABILITY IMAP4rev1] Welcome to IMAP',
        'TAG1 OK Logged in',
        'TAG2 OK SELECT completed',
        '* SEARCH 7',
        'TAG3 OK SEARCH completed',
        '* 1 FETCH (UID 7 BODY[1.2] "content")',
        'TAG4 OK FETCH completed',
        '* 1 FETCH (UID 7 BODY[1.2] "content" MODSEQ (43))',
        'TAG5 OK FETCH completed',
    ]);

    $mailbox = new Mailbox;
    $mailbox->connect(new ImapConnection($stream));
    $folder = new Folder($mailbox, 'INBOX');
    $message = $folder->messages()->only(MessageData::section('1.2'))->get()->first();

    expect($message->data()->get('BODY[1.2]'))->toBe('content');
    expect($message->bodyPart('1.2'))->toBe('content');
    $stream->assertWritten('TAG4 UID FETCH 7 (BODY.PEEK[1.2])');
    $stream->assertNotWritten('TAG5');

    expect($message->bodyPart('1.2', peek: false))->toBe('content');
    expect($message->modSequence())->toBe(43);
    $stream->assertWritten('TAG5 UID FETCH 7 (BODY[1.2])');
});

test('a complete message exposes its original bytes, headers and text', function (string $newline): void {
    $headers = "Subject: Report{$newline}{$newline}";
    $body = "First paragraph{$newline}{$newline}Second paragraph";
    $raw = $headers.$body;
    $message = new Message(new Folder(new Mailbox, 'INBOX'), new FetchedMessageData([
        'UID' => 7,
        'BODY[]' => $raw,
    ]));

    expect((string) $message)->toBe($raw)
        ->and($message->bodyPart(''))->toBe($raw)
        ->and($message->head(fetch: true))->toBe($headers)
        ->and($message->body())->toBe($body)
        ->and($message->subject())->toBe('Report')
        ->and($message->text())->toBe($body);
})->with(["\r\n", "\n"]);

test('fetching a complete message refreshes previously parsed sections', function (): void {
    $raw = "Subject: Updated\r\n\r\nMeeting at noon";
    $connection = ImapConnection::fake([
        '* OK [CAPABILITY IMAP4rev1] Welcome', 'TAG1 OK Logged in',
        'TAG2 OK SELECT completed',
        '* 1 FETCH (UID 7 BODY[] {'.strlen($raw).'}',
        $raw.')',
        'TAG3 OK FETCH completed',
    ]);
    $mailbox = Mailbox::make();
    $mailbox->connect($connection);
    $message = new Message(new Folder($mailbox, 'INBOX'), new FetchedMessageData([
        'UID' => 7,
        'BODY[HEADER]' => 'Subject: Original',
        'BODY[]<0>' => 'Subject: Up',
    ]));

    expect($message->subject())->toBe('Original');
    expect($message->bodyPart(''))->toBe($raw);
    expect($message->subject())->toBe('Updated');
    expect($message->text())->toBe('Meeting at noon');
    expect($message->data()->get('BODY[]<0>'))->toBe('Subject: Up');
    $connection->disconnect();
});

test('partial body sections are not treated as complete cached parts', function () {
    $stream = new FakeStream;
    $stream->open();
    $stream->feed([
        '* OK [CAPABILITY IMAP4rev1] Welcome to IMAP',
        'TAG1 OK Logged in',
        'TAG2 OK SELECT completed',
        '* 1 FETCH (UID 7 BODY[1.2] "complete content" EMAILID (M123))',
        'TAG3 OK FETCH completed',
    ]);

    $mailbox = new Mailbox;
    $mailbox->connect(new ImapConnection($stream));
    $message = new Message(new Folder($mailbox, 'INBOX'), new FetchedMessageData([
        'UID' => 7,
        'BODY[1.2]<0>' => 'partial',
        'FLAGS' => ['\\Seen'],
    ]));

    expect($message->bodyPart('1.2'))->toBe('complete content');
    expect($message->data()->get('BODY[1.2]<0>'))->toBe('partial');
    expect($message->data()->get('BODY[1.2]'))->toBe('complete content');
    expect($message->data()->get('EMAILID'))->toBe(['M123']);
    expect($message->flags())->toBe(['\\Seen']);
    $stream->assertWritten('TAG3 UID FETCH 7 (BODY.PEEK[1.2])');
});

test('body structure is fetched lazily and cached on the message', function (): void {
    $stream = new FakeStream;
    $stream->open();
    $stream->feed([
        '* OK [CAPABILITY IMAP4rev1] Welcome to IMAP',
        'TAG1 OK Logged in',
        'TAG2 OK SELECT completed',
        '* 1 FETCH (UID 7 BODYSTRUCTURE ("text" "plain" NIL NIL NIL "7bit" 7 1))',
        'TAG3 OK FETCH completed',
    ]);

    $mailbox = new Mailbox;
    $mailbox->connect(new ImapConnection($stream));
    $message = new Message(new Folder($mailbox, 'INBOX'), new FetchedMessageData([
        'UID' => 7,
        'FLAGS' => ['\\Seen'],
    ]));

    expect($message->bodyStructure())->toBeNull();
    $stream->assertNotWritten('TAG2');

    $structure = $message->bodyStructure(fetch: true);

    expect($structure)->toBeInstanceOf(BodyStructure::class);
    expect($structure->contentType())->toBe('text/plain');
    expect($structure->find('1'))->toBe($structure->root());
    expect($message->hasBodyStructure())->toBeTrue();
    expect($message->flags())->toBe(['\\Seen']);
    expect($message->bodyStructure(fetch: true))->toBe($structure);
    $stream->assertWritten('TAG3 UID FETCH 7 (BODYSTRUCTURE)');
    $stream->assertNotWritten('TAG4');
});

test('an empty body structure has no parsed parts on real or fake messages', function (): void {
    $data = parseBodyStructureResponse('* 1 FETCH (UID 7 BODYSTRUCTURE ())');
    $fake = FakeMessage::make(7)->withBodyStructure($data);
    $message = new Message(new Folder(new Mailbox, 'INBOX'), $fake->data());

    expect($fake->data()->bodyStructure())->toBe($data);
    expect($fake->hasBodyStructure())->toBeFalse();
    expect($fake->bodyStructure())->toBeNull();
    expect($message->data()->bodyStructure())->toBe($data);
    expect($message->hasBodyStructure())->toBeFalse();
    expect($message->bodyStructure(fetch: true))->toBeNull();
});

test('nested body parts are fetched using their full section numbers', function (): void {
    $stream = new FakeStream;
    $stream->open();
    $stream->feed([
        '* OK [CAPABILITY IMAP4rev1] Welcome to IMAP',
        'TAG1 OK Logged in',
        'TAG2 OK SELECT completed',
        '* 1 FETCH (UID 7 BODY[1.1] "Hello")',
        'TAG3 OK FETCH completed',
        '* 1 FETCH (UID 7 BODY[1.2] "<b>Hello</b>")',
        'TAG4 OK FETCH completed',
    ]);

    $mailbox = new Mailbox;
    $mailbox->connect(new ImapConnection($stream));
    $message = new Message(new Folder($mailbox, 'INBOX'), new FetchedMessageData([
        'UID' => 7,
        'BODYSTRUCTURE' => parseBodyStructureResponse(
            '* 1 FETCH (UID 7 BODYSTRUCTURE ((("text" "plain" NIL NIL NIL "7bit" 5 1) ("text" "html" NIL NIL NIL "7bit" 12 1) "alternative") "mixed"))'
        ),
    ]));

    expect($message->text(fetch: true))->toBe('Hello');
    expect($message->html(fetch: true))->toBe('<b>Hello</b>');

    $stream->assertWritten('TAG3 UID FETCH 7 (BODY.PEEK[1.1])');
    $stream->assertWritten('TAG4 UID FETCH 7 (BODY.PEEK[1.2])');
    $stream->assertNotWritten('BODYSTRUCTURE');
});

test('empty fetched headers do not trigger repeated fetches', function () {
    $stream = new FakeStream;
    $stream->open();
    $stream->feed([
        '* OK [CAPABILITY IMAP4rev1] Welcome to IMAP',
        'TAG1 OK Logged in',
        'TAG2 OK SELECT completed',
        '* 1 FETCH (UID 7 BODY[HEADER] "")',
        'TAG3 OK FETCH completed',
    ]);

    $mailbox = new Mailbox;
    $mailbox->connect(new ImapConnection($stream));
    $message = new Message(new Folder($mailbox, 'INBOX'), new FetchedMessageData(['UID' => 7]));

    expect($message->data()->has('BODY[HEADER]'))->toBeFalse();
    expect($message->head(fetch: true))->toBe('');
    expect($message->data()->has('BODY[HEADER]'))->toBeTrue();
    expect($message->head(fetch: true))->toBe('');
    $stream->assertWritten('TAG3 UID FETCH 7 (BODY.PEEK[HEADER])');
    $stream->assertNotWritten('TAG4');
});

test('lazy body loading ignores unsolicited uid updates before the requested response', function () {
    $stream = new FakeStream;
    $stream->feed([
        '* OK [CAPABILITY IMAP4rev1] Ready',
        'TAG1 OK Logged in',
        'TAG2 OK SELECT completed',
        '* 1 FETCH (UID 7 FLAGS (\\Seen) MODSEQ (43))',
        '* 1 FETCH (UID 7 BODY[1.2] "content")',
        'TAG3 OK FETCH completed',
    ]);

    $mailbox = Mailbox::make();
    $mailbox->connect(new ImapConnection($stream));
    $message = new Message(new Folder($mailbox, 'INBOX'), new FetchedMessageData(['UID' => 7]));

    expect($message->bodyPart('1.2'))->toBe('content');
    expect($message->bodyPart('1.2'))->toBe('content');
    $stream->assertWritten('TAG3 UID FETCH 7 (BODY.PEEK[1.2])');
    $stream->assertNotWritten('TAG4 UID FETCH');
});

test('sequence-number fetch data without a uid remains readable but cannot become a message', function () {
    $connection = ImapConnection::fake([
        '* PREAUTH Ready', 'TAG1 OK SELECT completed',
        '* 5 FETCH (FLAGS (\\Seen))', 'TAG2 OK FETCH completed',
    ]);
    $connection->connect('localhost');
    $connection->select();
    $result = $connection->fetch(5, 'FLAGS', ImapIdentifier::SequenceNumber);
    $data = $result->messages()->first();

    expect($data->sequenceNumber())->toBe(5);
    expect($data->flags())->toBe(['\\Seen']);
    expect($data->uid())->toBeNull();
    expect(fn (): Message => new Message(new Folder(new Mailbox, 'INBOX'), $data))
        ->toThrow(LogicException::class, 'The message UID was not fetched.');

    $connection->disconnect();
});
