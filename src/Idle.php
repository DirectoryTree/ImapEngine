<?php

namespace DirectoryTree\ImapEngine;

use DirectoryTree\ImapEngine\Exceptions\ImapConnectionClosedException;
use DirectoryTree\ImapEngine\Idle\Events\EventInterface;
use DirectoryTree\ImapEngine\Idle\Events\FolderSelected;
use DirectoryTree\ImapEngine\Idle\Events\MessagesExist;
use DirectoryTree\ImapEngine\Selection\OptionInterface;
use Generator;

class Idle
{
    use TracksMessageArrivals;

    /**
     * Constructor.
     */
    public function __construct(
        protected FolderInterface $folder
    ) {}

    /**
     * Await new messages, optionally customizing their query.
     *
     * @param  callable(MessageInterface): mixed  $callback
     * @param  (callable(MessageQueryInterface): MessageQueryInterface)|null  $query
     */
    public function await(callable $callback, ?callable $query = null, callable|int $timeout = 300, OptionInterface ...$options): void
    {
        $this->folder->events(function (EventInterface $event) use ($callback, $query) {
            $checkForArrivals = match (true) {
                $event instanceof FolderSelected => $this->resume($event->selection()),
                $event instanceof MessagesExist => true,
                default => false,
            };

            return $checkForArrivals ? $this->deliver($callback, $query) : null;
        }, $timeout, ...$options);
    }

    /**
     * Retrieve arrivals and deliver them in UID order.
     */
    protected function deliver(callable $callback, ?callable $query): ?bool
    {
        foreach ($this->messages($query) as $message) {
            if ($callback($message) === false) {
                return false;
            }
        }

        return null;
    }

    /**
     * Retrieve arrivals, retrying once if the application connection is lost.
     *
     * @return Generator<int, MessageInterface>
     */
    protected function messages(?callable $query): Generator
    {
        try {
            yield from $this->fetch($query);
        } catch (ImapConnectionClosedException) {
            $this->folder->mailbox()->reconnect();

            yield from $this->fetch($query);
        }
    }

    /**
     * Fetch arrivals that belong to the watching connection's UID validity.
     *
     * @return Generator<int, MessageInterface>
     */
    protected function fetch(?callable $query): Generator
    {
        $current = $this->folder->select(true);

        if ($this->uidValidity !== null && $current->uidValidity() !== $this->uidValidity) {
            return;
        }

        yield from $this->arrivals($query);
    }
}
