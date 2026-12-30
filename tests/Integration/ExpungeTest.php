<?php

use DirectoryTree\ImapEngine\MessageData;

test('deleting after switching folders only affects the original folder', function (bool $viaQuery) {
    $mailbox = mailbox();
    $source = $mailbox->folders()->create(uniqid('source-'));
    $other = $mailbox->folders()->create(uniqid('other-'));

    try {
        $query = $source->messages();
        $uid = $query->append("Subject: Target\r\n\r\nBody")->uid();
        $message = $query->findOrFail($uid);

        $otherUid = $other->messages()->append("Subject: Retained\r\n\r\nBody")->uid();

        expect($otherUid)->toBe($uid);

        $other->select();

        if ($viaQuery) {
            $query->destroy($uid, expunge: true);
        } else {
            $message->delete(expunge: true);
        }

        expect($other->messages()->with(MessageData::flags())->findOrFail($otherUid)->isDeleted())->toBeFalse();
        expect($source->messages()->find($uid))->toBeNull();
    } finally {
        $mailbox->inbox()->select();
        $source->delete();
        $other->delete();
    }
})->with(['saved query' => true, 'saved message' => false]);

test('targeted expunge preserves another clients deleted message', function () {
    $reader = mailbox();
    $folder = $reader->folders()->create(uniqid('expunge-'));

    try {
        $target = $folder->messages()->append("Subject: Target\r\n\r\nBody")->uid();
        $retained = $folder->messages()->append("Subject: Retained\r\n\r\nBody")->uid();

        $writer = mailbox();

        $writer->folders()->findOrFail($folder->path())->messages()->findOrFail($retained)->delete();
        $folder->messages()->findOrFail($target)->delete();

        $result = $folder->expunge([$target]);

        expect($result->sequenceNumbers())->toBe([1]);
        expect(collect($result->responses()->tagged())->sole()->successful())->toBeTrue();
        expect($folder->messages()->find($target))->toBeNull();

        $messages = $reader->connection()->fetch('1:*', ['UID', 'FLAGS'])->messages();

        expect($messages)->toHaveCount(1);
        expect($messages[0]->uid())->toBe($retained);
        expect($messages[0]->flags())->toContain('\\Deleted');
    } finally {
        $folder->delete();
    }
});
