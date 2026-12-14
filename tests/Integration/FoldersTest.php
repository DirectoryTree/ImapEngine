<?php

use DirectoryTree\ImapEngine\Collections\FolderCollection;
use DirectoryTree\ImapEngine\Exceptions\ImapCapabilityException;
use DirectoryTree\ImapEngine\Folder;
use Illuminate\Support\ItemNotFoundException;

beforeEach(function () {
    mailbox()->folders()->get()->reject(
        fn (Folder $folder) => $folder->name() === 'INBOX'
    )->each->delete();
});

test('get', function () {
    $folders = mailbox()->folders()->get();

    expect($folders)->toBeInstanceOf(FolderCollection::class);
    expect($folders)->not->toBeEmpty();
});

test('find', function () {
    $folder = mailbox()->folders()->find('INBOX');

    expect($folder)->toBeInstanceOf(Folder::class);
    expect($folder)->name()->toBe('INBOX');
});

test('find or fail', function () {
    $folder = mailbox()->folders()->findOrFail('INBOX');

    expect($folder)->toBeInstanceOf(Folder::class);
    expect($folder)->name()->toBe('INBOX');

    expect(function () {
        mailbox()->folders()->findOrFail('invalid');
    })->toThrow(ItemNotFoundException::class);
});

test('create', function () {
    $folder = mailbox()->folders()->create('foo');

    expect($folder)->toBeInstanceOf(Folder::class);
    expect($folder->path())->toBe('foo');
    expect($folder->name())->toBe('foo');
    expect($folder->delimiter())->toBe($folder->mailbox()->inbox()->delimiter());
});

test('first or create', function () {
    $folders = mailbox()->folders();

    $count = $folders->get()->count();

    $first = $folders->firstOrCreate('foo');

    expect($first)->toBeInstanceOf(Folder::class);

    $second = $folders->firstOrCreate('foo');

    expect($second->is($first))->toBeTrue();

    expect($folders->get())->toHaveCount($count + 1);
});

test('move', function () {
    $folders = mailbox()->folders();

    $folder = $folders->create('foo');

    $folder->move('bar');

    expect($folder->path())->toBe('bar');
    expect($folders->find('bar')->is($folder))->toBeTrue();
});

test('status', function () {
    $folder = mailbox()->inbox();

    expect($folder->status())->toHaveKeys([
        'MESSAGES',
        'UIDNEXT',
        'UIDVALIDITY',
        'UNSEEN',
    ]);
});

test('examine returns the folder selection details without selecting it for writing', function () {
    $folder = mailbox()->folders()->create('examined');
    $folder->messages()->append("Subject: selection test\r\n\r\nbody");

    $result = $folder->examine();

    expect($result->exists())->toBe(1);
    expect($folder->mailbox()->selected($folder))->toBeFalse();
    expect($result->uidValidity())->toBe($folder->select()->uidValidity());
});

test('delete', function () {
    $mailbox = mailbox();

    $folder = $mailbox->folders()->create('foo');

    $folder->delete();

    expect($mailbox->folders()->find('foo'))->toBeNull();
});

test('quota', function () {
    $folder = mailbox()->inbox();

    if (! $folder->mailbox()->capabilities()->supports('QUOTA')) {
        expect(fn () => $folder->quota())->toThrow(ImapCapabilityException::class);

        return;
    }

    expect($folder->quota())->toBeArray();
});

test('queries reselect the correct folder after examination', function () {
    $mailbox = mailbox();
    $selected = $mailbox->folders()->create('selected');
    $examined = $mailbox->folders()->create('examined');

    $selected->messages()->append("Subject: selection test\r\n\r\nbody");
    expect($selected->messages()->count())->toBe(1);

    $examined->examine();

    expect($selected->messages()->count())->toBe(1);
    expect($examined->messages()->count())->toBe(0);
});
