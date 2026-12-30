<?php

use DirectoryTree\Imap\FetchItemInterface;
use DirectoryTree\ImapEngine\MessageData;
use DirectoryTree\ImapEngine\MessageData\Body;

test('it creates fixed message data items', function (FetchItemInterface $item, string $command) {
    expect($item->key())->toBe($command)
        ->and($item->toImap())->toBe($command);
})->with([
    [MessageData::flags(), 'FLAGS'],
    [MessageData::size(), 'RFC822.SIZE'],
    [MessageData::internalDate(), 'INTERNALDATE'],
    [MessageData::bodyStructure(), 'BODYSTRUCTURE'],
    [MessageData::modSequence(), 'MODSEQ'],
]);

test('body sections preserve the seen flag by default', function (Body $item, string $section) {
    expect($item->toImap())->toBe("BODY.PEEK[$section]")
        ->and($item->key())->toBe("BODY[$section]");
})->with([
    [MessageData::headers(), 'HEADER'],
    [MessageData::text(), 'TEXT'],
    [MessageData::section('1.2'), '1.2'],
]);

test('body sections preserve the requested part and header field names', function (string $section): void {
    $item = MessageData::section($section);

    expect($item->toImap())->toBe("BODY.PEEK[$section]")
        ->and($item->key())->toBe("BODY[$section]");
})->with([
    '',
    '1.2.MIME',
    '2.text',
    '1.2.HEADER',
    'HEADER.FIELDS (From Subject)',
    '1.header.fields.not ("X-Tag(1)" To)',
    'HEADER.FIELDS ("X-\"Tag\"" X-Test[1])',
]);

test('invalid body sections are rejected when created', function (string $section): void {
    new Body($section);
})->with([
    'zero part number' => '1.0',
    'oversized part number' => '1.4294967296.MIME',
    'incomplete part number' => '1.',
    'unnumbered MIME header' => 'MIME',
    'extra section' => '1] BODY[TEXT',
    'trailing newline' => "TEXT\n",
    'empty field list' => 'HEADER.FIELDS ()',
    'invalid field name' => 'HEADER.FIELDS (From:)',
    'invalid quoted escape' => 'HEADER.FIELDS ("X-\Tag")',
    'missing closing quote' => 'HEADER.FIELDS ("Subject)',
    'extra closing parenthesis' => 'HEADER.FIELDS (From))',
])->throws(InvalidArgumentException::class);

test('body sections can mark the message as read when fetched', function (Body $item, string $command) {
    expect($item->markAsRead()->toImap())->toBe($command);
})->with([
    [MessageData::headers(), 'BODY[HEADER]'],
    [MessageData::text(), 'BODY[TEXT]'],
    [MessageData::section('1.2'), 'BODY[1.2]'],
]);

test('marking a message as read preserves the original preview and its response key', function () {
    $preview = MessageData::text()->partial(2, 4);
    $read = $preview->markAsRead();

    expect($preview->toImap())->toBe('BODY.PEEK[TEXT]<2.4>')
        ->and($read->toImap())->toBe('BODY[TEXT]<2.4>')
        ->and($read->key())->toBe($preview->key());
});
