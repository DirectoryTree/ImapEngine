<?php

namespace DirectoryTree\ImapEngine;

use DirectoryTree\Imap\Exceptions\ImapConnectionClosedException;
use DirectoryTree\Imap\Exceptions\ImapConnectionException;
use DirectoryTree\Imap\Selection\OptionInterface;
use DirectoryTree\ImapEngine\Idle\Events\EventInterface;
use DirectoryTree\ImapEngine\Idle\Events\FolderSelected;
use DirectoryTree\ImapEngine\Idle\Events\MessagesExist;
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
        $this->folder->events(function (EventInterface $event) use ($callback, $query): ?bool {
            if (! $event instanceof FolderSelected && ! $event instanceof MessagesExist) {
                return null;
            }

            return $this->deliver($this->messages($event, $query), $callback);
        }, $timeout, ...$options);
    }

    /**
     * Retrieve arrivals, retrying once if the application connection is lost.
     *
     * @return Generator<int, MessageInterface>
     */
    protected function messages(FolderSelected|MessagesExist $event, ?callable $query): Generator
    {
        try {
            yield from $this->fetch($event, $query);
        } catch (ImapConnectionClosedException) {
            $this->reconnect();

            yield from $this->fetch($event, $query);
        }
    }

    /**
     * Reconnect the application mailbox, retrying once after a connection failure.
     */
    protected function reconnect(): void
    {
        $mailbox = $this->folder->mailbox();

        try {
            $mailbox->reconnect();
        } catch (ImapConnectionException) {
            sleep(1);

            $mailbox->reconnect();
        }
    }

    /**
     * Fetch arrivals that belong to the watching connection's UID validity.
     *
     * @return Generator<int, MessageInterface>
     */
    protected function fetch(FolderSelected|MessagesExist $event, ?callable $query): Generator
    {
        if ($event instanceof FolderSelected && ! $this->resume($event->selection())) {
            return;
        }

        $current = $this->folder->select(true);

        if ($this->uidValidity !== null && $current->uidValidity() !== $this->uidValidity) {
            return;
        }

        yield from $this->arrivals($query);
    }
}
