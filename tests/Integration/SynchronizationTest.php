<?php

use DirectoryTree\Imap\Selection\CondStore;
use DirectoryTree\Imap\Selection\QuickResync;
use DirectoryTree\Imap\Store\UnchangedSince;
use DirectoryTree\ImapEngine\MessageData;

beforeEach(function () {
    $capabilities = mailbox()->capabilities();

    foreach (['CONDSTORE', 'QRESYNC', 'UIDPLUS'] as $capability) {
        if (getenv('MAILBOX_SERVER') === 'dovecot') {
            expect($capabilities->isSupported($capability))->toBeTrue();
        }

        if (! $capabilities->isSupported($capability)) {
            test()->markTestSkipped("Server does not support {$capability}.");
        }
    }
});

test('reading a body section keeps its latest modification sequence', function (?int $length): void {
    $folder = mailbox()->folders()->create(uniqid('read-'));

    try {
        $uid = $folder->messages()->append("Subject: Read\r\n\r\nabcdef")->uid();
        $folder->select(true, new CondStore);

        $messages = $folder->messages()->with(MessageData::flags(), MessageData::modSequence());
        $message = $messages->findOrFail($uid);
        $before = $message->modSequence();

        expect($message->bodyPart('TEXT', peek: false, length: $length))->toStartWith('abc');

        expect($message->isSeen())->toBeTrue()
            ->and($message->modSequence())->toBeGreaterThan($before)
            ->and($message->modSequence())->toBe($messages->findOrFail($uid)->modSequence());
    } finally {
        $folder->delete();
    }
})->with(['partial' => [3], 'full' => [null]]);

test('changed since returns updated and new messages but not unchanged messages', function () {
    $reader = mailbox();
    $folder = $reader->folders()->create(uniqid('sync-'));

    try {
        $unchanged = $folder->messages()->append("Subject: Unchanged\r\n\r\nBody")->uid();
        $updated = $folder->messages()->append("Subject: Updated\r\n\r\nBody")->uid();

        $checkpoint = $folder->select(true, new CondStore);

        expect($checkpoint->highestModSequence())->toBeGreaterThan(0);

        $writer = mailbox();
        $other = $writer->folders()->findOrFail($folder->path());

        $other->messages()->findOrFail($updated)->markSeen();

        $added = $other->messages()->append("Subject: Added\r\n\r\nBody")->uid();

        $changes = $folder->messages()->changesSince($checkpoint->highestModSequence(), [$unchanged, $updated, $added]);

        $messages = $changes->messages();

        expect($messages)->toHaveCount(2);
        expect($messages->find($unchanged))->toBeNull();
        expect($messages->find($added))->not->toBeNull();
        expect($messages->find($updated)->flags())->toContain('\\Seen');
        expect($messages->find($updated)->modSequence())->toBeGreaterThan($checkpoint->highestModSequence());
    } finally {
        $folder->delete();
    }
});

test('quick resync reconciles changed and vanished messages after reconnecting', function () {
    $reader = mailbox();
    $folder = $reader->folders()->create(uniqid('resync-'));

    try {
        $updated = $folder->messages()->append("Subject: Updated\r\n\r\nBody")->uid();
        $removed = $folder->messages()->append("Subject: Removed\r\n\r\nBody")->uid();

        $checkpoint = $folder->select(true, new CondStore);

        $reader->disconnect();

        $writer = mailbox();
        $other = $writer->folders()->findOrFail($folder->path());

        $other->messages()->findOrFail($updated)->markSeen();
        $other->messages()->findOrFail($removed)->delete();
        $other->expunge([$removed]);

        $added = $other->messages()->append("Subject: Added\r\n\r\nBody")->uid();

        $reader->reconnect();

        $selection = $folder->select(true, new QuickResync($checkpoint->uidValidity(), $checkpoint->highestModSequence(), [$updated, $removed]));

        expect($selection->uidValidity())->toBe($checkpoint->uidValidity());
        expect($selection->highestModSequence())->toBeGreaterThan($checkpoint->highestModSequence());
        expect($selection->changes()->vanishedUids()->all())->toBe([$removed]);

        $message = $selection->changes()->messages()->find($updated);

        expect($message)->not->toBeNull();
        expect($message->flags())->toContain('\\Seen');
        expect($folder->messages()->uid($checkpoint->uidNext().':*')->get()->map->uid()->all())->toBe([$added]);
        expect($folder->messages()->get()->map->uid()->all())->toEqualCanonicalizing([$updated, $added]);
    } finally {
        $folder->delete();
    }
});

test('conditional flag updates reject stale checkpoints and accept current checkpoints', function () {
    $reader = mailbox();
    $folder = $reader->folders()->create(uniqid('conflict-'));

    try {
        $uid = $folder->messages()->append("Subject: Conflict\r\n\r\nBody")->uid();

        $checkpoint = $folder->select(true, new CondStore);

        $writer = mailbox();

        $writer->folders()->findOrFail($folder->path())->messages()->findOrFail($uid)->markSeen();

        $result = $reader->connection()->store($uid, ['\\Flagged'], modifiers: new UnchangedSince($checkpoint->highestModSequence()));

        expect($result->modified()->all())->toBe([$uid]);

        $current = $reader->connection()->fetch($uid, ['UID', 'FLAGS', 'MODSEQ'])->messages()->first();

        expect($current->flags())->toContain('\\Seen')->not->toContain('\\Flagged');

        $result = $reader->connection()->store($uid, ['\\Flagged'], modifiers: new UnchangedSince($current->modSequence()));

        expect($result->response()->successful())->toBeTrue();
        expect($result->modified()->all())->toBe([]);

        $current = $reader->connection()->fetch($uid, ['UID', 'FLAGS'])->messages()->first();

        expect($current->flags())->toContain('\\Seen', '\\Flagged');
    } finally {
        $folder->delete();
    }
});
