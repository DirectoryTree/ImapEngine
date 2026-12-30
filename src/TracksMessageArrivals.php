<?php

namespace DirectoryTree\ImapEngine;

use DirectoryTree\Imap\SelectionResult;
use Generator;

trait TracksMessageArrivals
{
    /**
     * The UID validity of the folder being monitored.
     */
    protected ?int $uidValidity = null;

    /**
     * The first UID that has not yet been delivered.
     */
    protected ?int $nextUid = null;

    /**
     * Resume the previous cursor, or start after existing messages on a new selection.
     */
    protected function resume(SelectionResult $selection): bool
    {
        if ($this->nextUid !== null && $this->uidValidity === $selection->uidValidity()) {
            return true;
        }

        $this->nextUid = $selection->uidNext() ?? $this->getNextUid();
        $this->uidValidity = $selection->uidValidity();

        return false;
    }

    /**
     * Determine the next UID from the folder's existing messages.
     */
    protected function getNextUid(): int
    {
        return ($this->folder->messages()->orderByUid('desc')->first()?->uid() ?? 0) + 1;
    }

    /**
     * Deliver arrivals and advance the cursor after each successful callback.
     *
     * @param  iterable<MessageInterface>  $messages
     * @param  callable(MessageInterface): mixed  $callback
     */
    protected function deliver(iterable $messages, callable $callback): ?bool
    {
        foreach ($messages as $message) {
            $result = $callback($message);

            $this->nextUid = $message->uid() + 1;

            if ($result === false) {
                return false;
            }
        }

        return null;
    }

    /**
     * Yield arrivals in UID order.
     *
     * @return Generator<int, MessageInterface>
     */
    protected function arrivals(?callable $query): Generator
    {
        $messages = $this->folder->messages()->with(MessageData::flags());

        $messages = $query ? $query($messages) : $messages;

        foreach ($messages->uid($this->nextUid.':*')->orderByUid()->cursor() as $message) {
            // Reversed IMAP ranges can include an older UID when no arrivals exist.
            if ($message->uid() < $this->nextUid) {
                continue;
            }

            yield $message;
        }
    }
}
