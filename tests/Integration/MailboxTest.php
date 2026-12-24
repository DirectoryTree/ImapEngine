<?php

use DirectoryTree\ImapEngine\Folder;

test('connect', function () {
    $mailbox = mailbox();

    $mailbox->connect();
})->throwsNoExceptions();

test('the inbox can be queried before loading its folder metadata', function () {
    $mailbox = mailbox();
    $inbox = $mailbox->inbox();
    $query = $inbox->messages()->unseen();

    expect($inbox)->toBeInstanceOf(Folder::class);
    expect($mailbox->connected())->toBeFalse();
    expect($query->count())->toBeInt();
    expect($mailbox->selected($inbox))->toBeTrue();

    $listed = $mailbox->folders()->findOrFail('INBOX');

    expect($inbox->attributes())->toBe($listed->attributes());
    expect($inbox->delimiter())->toBe($listed->delimiter());
});

test('capabilities', function () {
    $mailbox = mailbox();

    expect(array_flip($mailbox->capabilities()->advertised()))->toHaveKeys([
        'IMAP4REV1',
        'LITERAL+',
        'UIDPLUS',
        'SORT',
        'IDLE',
        'MOVE',
    ]);
});

test('select', function () {
    $mailbox = mailbox();

    $mailbox->select($inbox = $mailbox->inbox());

    expect($mailbox->selected($inbox))->toBeTrue();
});
