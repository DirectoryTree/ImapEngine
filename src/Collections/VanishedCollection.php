<?php

namespace DirectoryTree\ImapEngine\Collections;

use DirectoryTree\ImapEngine\Support\MessageSetMatcher;
use DirectoryTree\ImapEngine\Vanished;
use Generator;
use Illuminate\Support\Collection;
use Illuminate\Support\LazyCollection;

/**
 * @extends Collection<int, Vanished>
 */
class VanishedCollection extends Collection
{
    /**
     * Filter vanished UIDs to those belonging to the given message set.
     */
    public function forMessageSet(string $set): static
    {
        $matcher = new MessageSetMatcher($set);

        return $this->map(
            fn (Vanished $vanished) => $vanished->forMessageSet($matcher)
        )->reject(
            fn (Vanished $vanished) => $vanished->uids()->isEmpty()
        )->values();
    }

    /**
     * Get each vanished UID once, in the order it first appeared.
     *
     * @return LazyCollection<int, int>
     */
    public function uids(): LazyCollection
    {
        $groups = $this->all();

        return new LazyCollection(static function () use ($groups): Generator {
            $seen = [];

            foreach ($groups as $group) {
                foreach ($group->uids() as $uid) {
                    if (isset($seen[$uid])) {
                        continue;
                    }

                    $seen[$uid] = true;

                    yield $uid;
                }
            }
        });
    }
}
