<?php

use DirectoryTree\ImapEngine\BodyStructure;
use DirectoryTree\ImapEngine\Enums\ImapFlag;
use DirectoryTree\ImapEngine\MessageData;
use DirectoryTree\ImapEngine\Testing\FakeMessage;

test('a new fake message starts without flags or contents', function (): void {
    $message = new FakeMessage(1);

    expect($message->uid())->toBe(1);
    expect($message->flags())->toBe([]);
    expect($message->data()->get(MessageData::flags()))->toBe([]);
    expect($message->isSeen())->toBeFalse();
    expect($message->isEmpty())->toBeTrue();
    expect($message->size())->toBe(0);
});

test('fluent setters update the same message and replace previously configured flags', function (): void {
    $message = FakeMessage::make(7);

    $configured = $message->withHeaders('Subject: Monday')
        ->withBody('Meeting at noon')
        ->withFlags([ImapFlag::Seen, 'project'])
        ->withModSequence(43)
        ->withBodyPart('1.2', 'Attachment contents');

    expect($configured)->toBe($message);
    expect($message->uid())->toBe(7);
    expect($message->subject())->toBe('Monday');
    expect($message->text())->toBe('Meeting at noon');
    expect($message->flags())->toBe(['\\Seen', 'project']);
    expect($message->isSeen())->toBeTrue();
    expect($message->modSequence())->toBe(43);
    expect($message->bodyPart('1.2'))->toBe('Attachment contents');

    $message->withFlags([ImapFlag::Draft])->withModSequence(null);

    expect($message->flags())->toBe(['\\Draft']);
    expect($message->modSequence())->toBeNull();
});

test('raw messages split at the first blank line and preserve the original bytes', function (string $newline): void {
    $headers = "Subject: Monday{$newline}X-Test: value{$newline}{$newline}";
    $body = "Reminder: bring milk{$newline}{$newline}  Second paragraph{$newline}";
    $message = FakeMessage::fromRaw(7, $headers.$body);

    expect($message->uid())->toBe(7);
    expect($message->data()->head())->toBe($headers);
    expect($message->data()->body())->toBe($body);
    expect($message->subject())->toBe('Monday');
    expect((string) $message)->toBe($headers.$body);
    expect($message->size())->toBe(strlen($headers.$body));
})->with(["\r\n", "\n"]);

test('a fake keeps the complete message in sync with changes to individual sections', function (): void {
    $raw = "Subject: Monday\r\n\r\nMorning";
    $message = FakeMessage::make(7)->with(MessageData::section(''), $raw);

    expect($message->subject())->toBe('Monday');
    expect($message->text())->toBe('Morning');
    expect($message->size())->toBe(strlen($raw));

    $message->withBody('Afternoon');

    expect($message->bodyPart(''))->toBe("Subject: Monday\r\n\r\nAfternoon");
    expect($message->text())->toBe('Afternoon');

    $message->withBodyPart('', 'Subject: Tuesday');

    expect($message->subject())->toBe('Tuesday');
    expect($message->data()->body())->toBe('');
    expect((string) $message)->toBe('Subject: Tuesday');
});

test('a header-only fixture omits unconfigured fetch items', function (): void {
    $message = FakeMessage::fromRaw(7, 'Subject: Monday');

    expect($message->data()->head())->toBe('Subject: Monday');
    expect($message->data()->has(MessageData::text()))->toBeFalse();
    expect($message->data()->has(MessageData::bodyStructure()))->toBeFalse();
    expect($message->data()->has(MessageData::modSequence()))->toBeFalse();
    expect($message->size())->toBe(strlen('Subject: Monday'));
});

test('a raw message with an empty body retains its text section', function (): void {
    $message = FakeMessage::fromRaw(7, "Subject: Monday\r\n\r\n");

    expect($message->data()->get(MessageData::text()))->toBe('');
    expect((string) $message)->toBe("Subject: Monday\r\n\r\n");
});

test('empty raw input leaves both sections unconfigured', function (): void {
    $message = FakeMessage::fromRaw(7, '');

    expect($message->isEmpty())->toBeTrue();
    expect($message->data()->has(MessageData::headers()))->toBeFalse();
    expect($message->data()->has(MessageData::text()))->toBeFalse();
    expect($message->size())->toBe(0);
});

test('it replaces the configured value for the same fetch item', function () {
    $preview = MessageData::text()->partial(0, 4);
    $message = FakeMessage::make(7)->with($preview, 'test');

    expect($message->data()->get($preview))->toBe('test');

    $message->with($preview, null);

    expect($message->data()->has($preview))->toBeTrue();
    expect($message->data()->get($preview, 'missing'))->toBeNull();
});

test('configured headers and text form a readable message', function (string $headers): void {
    $message = FakeMessage::make(7)
        ->withHeaders($headers)
        ->withBody('Meeting at noon');

    expect($message->isEmpty())->toBeFalse();
    expect($message->data()->head())->toBe($headers);
    expect($message->subject())->toBe('Monday');
    expect($message->text())->toBe('Meeting at noon');
    expect((string) $message)->toBe("Subject: Monday\r\n\r\nMeeting at noon");
    expect($message->size())->toBe(strlen((string) $message));
    expect($message->data()->size())->toBe($message->size());
})->with([
    'no trailing newline' => 'Subject: Monday',
    'trailing newline' => "Subject: Monday\r\n",
    'trailing blank line' => "Subject: Monday\r\n\r\n",
]);

test('a body without headers starts after an empty header block', function (): void {
    $body = "Subject: part of the body\r\n\r\n  Second paragraph";
    $message = FakeMessage::make(7)->withBody($body);

    expect($message->subject())->toBeNull();
    expect($message->text())->toBe($body);
    expect($message->parse()->getTextContent())->toBe($body);
    expect((string) $message)->toBe("\r\n".$body);
    expect($message->size())->toBe(strlen((string) $message));

    $message->withBody(null);

    expect($message->isEmpty())->toBeTrue();
    expect($message->data()->has(MessageData::text()))->toBeTrue();
    expect($message->size())->toBe(0);
});

test('plain text fixtures retain all paragraphs without a header block', function (): void {
    $contents = "Reminder: bring milk\n\nSecond paragraph";
    $message = FakeMessage::make(7)->withBody($contents);

    expect($message->data()->has(MessageData::headers()))->toBeFalse();
    expect($message->data()->body())->toBe($contents);
    expect($message->text())->toBe($contents);
    expect((string) $message)->toBe("\r\n".$contents);
    expect($message->size())->toBe(strlen((string) $message));
});

test('a parsed fake can be serialized and updated independently', function (): void {
    $message = FakeMessage::fromRaw(7, "Subject: Monday\n\nMeeting at noon")
        ->withFlags([ImapFlag::Seen])
        ->withModSequence(43);

    expect($message->subject())->toBe('Monday');

    $restored = unserialize(serialize($message));

    expect($restored->is($message))->toBeTrue();
    expect($restored->modSequence())->toBe(43);
    expect($restored->text())->toBe('Meeting at noon');

    $restored->with(MessageData::text(), 'Updated');

    expect((string) $restored)->toBe("Subject: Monday\n\nUpdated");
    expect($restored->size())->toBe(strlen((string) $restored));
    expect($message->text())->toBe('Meeting at noon');
});

test('changing the body replaces an explicit size with the new byte count', function (): void {
    $message = FakeMessage::make(7)
        ->withSize(0)
        ->withBody('Résumé');

    expect($message->size())->toBe(strlen("\r\nRésumé"));
    expect($message->data()->size())->toBe($message->size());
});

test('an explicit size can be cleared without changing the contents', function (): void {
    $message = FakeMessage::make(7)
        ->withBody('Résumé')
        ->withSize(0);

    expect($message->size())->toBe(0);
    expect($message->data()->size())->toBe(0);

    $message->withSize(null);

    expect($message->size())->toBe(strlen("\r\nRésumé"));
    expect($message->data()->size())->toBe($message->size());
});

test('replacing a fetched section refreshes the parsed message and preserves the other section', function (): void {
    $message = FakeMessage::fromRaw(7, "Subject: Monday\r\n\r\nMeeting at noon")
        ->withSize(250);

    $original = $message->data();

    expect($message->data())->toBe($original);
    expect($original->head())->toBe("Subject: Monday\r\n\r\n");
    expect($original->body())->toBe('Meeting at noon');
    expect($message->subject())->toBe('Monday');

    $message->withHeaders("Subject: Tuesday\r\n\r\n");

    expect($message->subject())->toBe('Tuesday');
    expect($message->text())->toBe('Meeting at noon');
    expect($message->size())->toBe(strlen("Subject: Tuesday\r\n\r\nMeeting at noon"));
    expect($original->size())->toBe(250);
    expect($original->head())->toBe("Subject: Monday\r\n\r\n");

    $message->withBody('Meeting at five');

    expect($message->subject())->toBe('Tuesday');
    expect($message->text())->toBe('Meeting at five');
    expect($message->data()->body())->toBe('Meeting at five');
    expect($message->size())->toBe(strlen("Subject: Tuesday\r\n\r\nMeeting at five"));
    expect((string) $message)->toBe("Subject: Tuesday\r\n\r\nMeeting at five");
});

test('metadata and partial sections leave parsed contents intact', function (): void {
    $message = FakeMessage::fromRaw(7, "Subject: Monday\r\n\r\nMeeting at noon");
    $message->withSize(250);
    $parsed = $message->parse();

    $message->markRead();
    $message->withModSequence(43)
        ->with(MessageData::text()->partial(0, 4), 'Meet')
        ->withBodyPart('1.2', 'Attachment');

    expect($message->parse())->toBe($parsed);
    expect($message->size())->toBe(250);
    expect($message->data()->flags())->toBe(['\\Seen']);
    expect($message->text())->toBe('Meeting at noon');
    expect($message->bodyPart('TEXT', length: 4))->toBe('Meet');
    expect($message->bodyPart('1.2'))->toBe('Attachment');
    expect($message->bodyPart('1.3'))->toBeNull();
});

test('fake body reads use configured ranges before slicing a full section', function (): void {
    $message = FakeMessage::make(7)
        ->withBodyPart('1.2', 'abcdefghij')
        ->with(MessageData::section('1.2')->partial(2, 4), 'CDEF')
        ->with(MessageData::section('1.2')->partial(6, 4), null);

    expect($message->bodyPart('1.2', offset: 2, length: 4))->toBe('CDEF');
    expect($message->bodyPart('1.2', offset: 2, length: 2))->toBe('CD');
    expect($message->bodyPart('1.2', offset: 6, length: 4))->toBeNull();
    expect($message->bodyPart('1.2', offset: 8, length: 4))->toBe('ij');
    expect($message->bodyPart('1.2', offset: 10, length: 4))->toBe('');
    expect($message->isSeen())->toBeFalse();

    expect($message->bodyPart('1.2', peek: false))->toBe('abcdefghij');
    expect($message->isSeen())->toBeTrue();
    expect($message->data()->flags())->toBe(['\\Seen']);
});

test('configured fetch items stay in sync with message properties', function (): void {
    $structure = parseBodyStructureResponse(
        '* 1 FETCH (UID 7 BODYSTRUCTURE ("text" "plain" ("charset" "utf-8") NIL NIL "7bit" 42 3))'
    );

    $message = FakeMessage::make(7)
        ->withSize(42)
        ->withModSequence(43)
        ->withBodyStructure($structure)
        ->withFlags([ImapFlag::Seen]);

    $data = $message->data();

    expect($message->size())->toBe(42);
    expect($data->size())->toBe(42);
    expect($data->get(MessageData::size()))->toBe(42);
    expect($message->modSequence())->toBe(43);
    expect($data->modSequence())->toBe(43);
    expect($data->get(MessageData::modSequence()))->toBe([43]);
    expect($message->hasBodyStructure())->toBeTrue();
    expect($message->bodyStructure())->toBeInstanceOf(BodyStructure::class);
    expect($message->bodyStructure()->contentType())->toBe('text/plain');
    expect($message->bodyStructure()->text()->partNumber())->toBe('1');
    expect($message->bodyStructure()->text()->charset())->toBe('utf-8');
    expect($data->bodyStructure())->toBe($structure);
    expect($data->get(MessageData::bodyStructure()))->toBe([
        'text', 'plain', ['charset', 'utf-8'], null, null, '7bit', '42', '3',
    ]);
    expect($message->isSeen())->toBeTrue();

    $message->markUnread();

    expect($message->data()->get(MessageData::flags()))->toBe([]);
});

test('replacing or clearing the body structure updates both message accessors', function (): void {
    $plain = parseBodyStructureResponse(
        '* 1 FETCH (UID 7 BODYSTRUCTURE ("text" "plain" NIL NIL NIL "7bit" 12 1))'
    );
    $alternative = parseBodyStructureResponse(
        '* 1 FETCH (UID 7 BODYSTRUCTURE (("text" "plain" NIL NIL NIL "7bit" 12 1) ("text" "html" NIL NIL NIL "7bit" 19 1) "alternative"))'
    );
    $message = FakeMessage::make(7)->withBodyStructure($plain);

    expect($message->bodyStructure()->html())->toBeNull();

    $message->withBodyStructure($alternative);

    expect($message->bodyStructure()->subtype())->toBe('alternative')
        ->and($message->bodyStructure()->html()->partNumber())->toBe('2')
        ->and($message->data()->bodyStructure())->toBe($alternative);

    $message->withBodyStructure(null);

    expect($message->hasBodyStructure())->toBeFalse()
        ->and($message->bodyStructure())->toBeNull()
        ->and($message->data()->bodyStructure())->toBeNull();
});

test('it returns uid correctly', function () {
    $message = new FakeMessage(123);

    expect($message->uid())->toBe(123);
});

test('an existing empty header block is preserved when casting to a string', function (): void {
    $message = FakeMessage::fromRaw(1, "\r\nHello world");

    expect((string) $message)->toBe("\r\nHello world");
    expect($message->text())->toBe('Hello world');
});

test('it can store message content', function () {
    $content = <<<'EOT'
From: "John Doe" <john@example.com>
To: "Jane Smith" <jane@example.com>
Subject: Test Subject
Date: Wed, 19 Feb 2025 12:34:56 -0500
Message-ID: <unique-id@example.com>
MIME-Version: 1.0
Content-Type: text/plain; charset="UTF-8"

Hello World
EOT;

    $message = FakeMessage::fromRaw(1, $content);

    expect($message->date()->toDateTimeString())->toBe('2025-02-19 12:34:56');
    expect($message->subject())->toBe('Test Subject');
    expect($message->messageId())->toBe('unique-id@example.com');
    expect($message->from()->email())->toBe('john@example.com');
    expect($message->to())->toHaveCount(1);
    expect($message->to()[0]->email())->toBe('jane@example.com');
    expect((string) $message)->toBe($content);
});

test('it handles empty content', function () {
    $message = new FakeMessage(1);

    // Don't call methods that would trigger parse() on an empty message
    expect($message->uid())->toBe(1);
    expect((string) $message)->toBe('');
});

test('it can determine if two messages are the same', function () {
    $message1 = FakeMessage::make(1)->withFlags([ImapFlag::Seen])->withBody('Test content');
    $message2 = FakeMessage::make(1)->withFlags([ImapFlag::Seen])->withBody('Test content');
    $message3 = FakeMessage::make(2)->withFlags([ImapFlag::Seen])->withBody('Test content');
    $message4 = FakeMessage::make(1)->withFlags([ImapFlag::Draft])->withBody('Test content');
    $message5 = FakeMessage::make(1)->withFlags([ImapFlag::Seen])->withBody('Different content');

    // Same messages
    expect($message1->is($message2))->toBeTrue();

    // Different UID
    expect($message1->is($message3))->toBeFalse();

    // Different flags
    expect($message1->is($message4))->toBeFalse();

    // Different content
    expect($message1->is($message5))->toBeFalse();
});

test('it can add flags using flag method', function () {
    $message = FakeMessage::make(1)->withBody('Test content');

    expect($message->flags())->toBe([]);
    expect($message->isSeen())->toBeFalse();
    expect($message->isFlagged())->toBeFalse();

    // Add Seen flag
    $message->flag('\\Seen', '+');
    expect($message->flags())->toContain('\\Seen');
    expect($message->hasFlag(ImapFlag::Seen))->toBeTrue();
    expect($message->isSeen())->toBeTrue();

    // Add Flagged flag
    $message->flag('\\Flagged', '+');
    expect($message->flags())->toContain('\\Flagged');
    expect($message->hasFlag(ImapFlag::Flagged))->toBeTrue();
    expect($message->isFlagged())->toBeTrue();
    expect($message->flags())->toHaveCount(2);
});

test('it can remove flags using flag method', function () {
    $message = FakeMessage::make(1)->withFlags([ImapFlag::Seen, ImapFlag::Flagged])->withBody('Test content');

    expect($message->flags())->toContain('\\Seen');
    expect($message->flags())->toContain('\\Flagged');
    expect($message->hasFlag(ImapFlag::Seen))->toBeTrue();
    expect($message->hasFlag(ImapFlag::Flagged))->toBeTrue();
    expect($message->isSeen())->toBeTrue();
    expect($message->isFlagged())->toBeTrue();

    // Remove Seen flag
    $message->flag('\\Seen', '-');
    expect($message->flags())->not->toContain('\\Seen');
    expect($message->isSeen())->toBeFalse();
    expect($message->isFlagged())->toBeTrue();

    // Remove Flagged flag
    $message->flag('\\Flagged', '-');
    expect($message->flags())->not->toContain('\\Flagged');
    expect($message->isFlagged())->toBeFalse();
    expect($message->flags())->toBeEmpty();
});

test('it can replace the configured size', function (): void {
    $message = FakeMessage::make(1)->withSize(12);

    expect($message->size())->toBe(12);

    $message->with(MessageData::size(), 1024);

    expect($message->size())->toBe(1024);
    expect($message->data()->size())->toBe(1024);
});

test('it returns size from contents when size is not set', function () {
    $message = FakeMessage::make(1)->withBody('Test content');

    expect($message->size())->toBe(strlen("\r\nTest content"));
});
