<?php

use DirectoryTree\ImapEngine\MessageData;
use DirectoryTree\ImapEngine\MessageData\Body;
use DirectoryTree\ImapEngine\MessageData\FetchItemInterface;

test('it creates fixed message data items', function (FetchItemInterface $item, string $command) {
    expect($item->key())->toBe($command)
        ->and($item->toImap())->toBe($command);
})->with([
    [MessageData::flags(), 'FLAGS'],
    [MessageData::size(), 'RFC822.SIZE'],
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
