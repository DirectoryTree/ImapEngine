<?php

use DirectoryTree\Imap\Exceptions\ImapCapabilityException;
use DirectoryTree\ImapEngine\Collections\FolderCollection;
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

test('a query still searches its own folder after a direct mailbox switch', function (): void {
    $mailbox = mailbox();
    $source = $mailbox->folders()->create('Source');
    $archive = $mailbox->folders()->create('Archive');
    $source->messages()->append("Subject: Meeting\r\n\r\nAgenda");

    $query = $source->messages();
    expect($query->count())->toBe(1);

    $mailbox->connection()->select($archive->path());

    expect($query->count())->toBe(1);
});

test('international folder paths can be reused for lookups and message transfers', function (): void {
    $folders = mailbox()->folders();
    $source = $folders->create('Équipe & RH');
    $destination = $folders->create('Réunions & notes');

    expect($source->path())->toBe('Équipe & RH')
        ->and($folders->findOrFail($source->path())->is($source))->toBeTrue();

    $uid = $source->messages()->append("Subject: Meeting\r\n\r\nAgenda")->uid();
    $message = $source->messages()->findOrFail($uid);

    $message->copy($destination->path());
    $message->move($destination->path(), expunge: true);

    expect($source->messages()->count())->toBe(0)
        ->and($destination->messages()->count())->toBe(2);

    expect($destination->messages()->copy($source->path()))->toBe(2)
        ->and($destination->messages()->move($source->path(), expunge: true))->toBe(2)
        ->and($source->messages()->count())->toBe(4)
        ->and($destination->messages()->count())->toBe(0);
});

test('international folders remain accessible when the session encoding changes', function (string $capability): void {
    $mailbox = mailbox();

    if (! $mailbox->capabilities()->isAdvertised($capability)) {
        test()->markTestSkipped("Server does not support {$capability}.");
    }

    $folders = $mailbox->folders();
    $original = $folders->create('Équipe & RH');

    $mailbox->enable($capability);

    $folder = $folders->findOrFail($original->path());

    expect($folder->path())->toBe('Équipe & RH')
        ->and($original->is($folder))->toBeTrue()
        ->and($original->status())->toHaveKey('UIDVALIDITY');

    $created = $folders->create('Réunions & notes');

    $first = $created->messages()->append("Subject: First\r\n\r\nOne")->uid();
    $created->messages()->append("Subject: Second\r\n\r\nTwo");
    $cursor = $created->messages()->cursorPaginate(1)->nextCursor()->encode();

    $mailbox->reconnect();

    $listed = $folders->findOrFail($created->path());

    expect($listed->path())->toBe('Réunions & notes')
        ->and($listed->is($created))->toBeTrue()
        ->and($listed->messages()->cursorPaginate(1, $cursor)->items()->sole()->uid())->toBe($first);

    $created->move('Décisions & notes');

    expect($created->path())->toBe('Décisions & notes')
        ->and($folders->findOrFail($created->path())->is($created))->toBeTrue();
})->with(['UTF8=ACCEPT', 'IMAP4REV2']);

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

    if (! $folder->mailbox()->capabilities()->isSupported('QUOTA')) {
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
