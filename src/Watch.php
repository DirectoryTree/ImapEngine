<?php

namespace DirectoryTree\ImapEngine;

use Closure;
use DirectoryTree\ImapEngine\Connection\Responses\UntaggedResponse;
use DirectoryTree\ImapEngine\Exceptions\ImapConnectionClosedException;
use DirectoryTree\ImapEngine\Exceptions\ImapConnectionTimedOutException;
use DirectoryTree\ImapEngine\Idle\Events\EventInterface;
use DirectoryTree\ImapEngine\Idle\Events\FolderSelected;
use DirectoryTree\ImapEngine\Idle\Events\MessageExpunged;
use DirectoryTree\ImapEngine\Idle\Events\MessageFetched;
use DirectoryTree\ImapEngine\Idle\Events\MessagesExist;
use DirectoryTree\ImapEngine\Idle\Events\MessagesVanished;
use DirectoryTree\ImapEngine\Idle\Events\ResponseEvent;
use DirectoryTree\ImapEngine\Idle\Events\UnknownEvent;
use Generator;

class Watch
{
    /**
     * Create a watcher for a folder on a dedicated connection.
     */
    public function __construct(
        protected FolderInterface $folder,
        protected Closure|int $timeout,
        protected array $options = [],
    ) {}

    /**
     * Await mailbox events until the callback returns false or the timeout stops renewal.
     *
     * Callback exceptions propagate to the caller.
     *
     * @param  callable(EventInterface): mixed  $callback
     */
    public function await(callable $callback): void
    {
        try {
            foreach ($this->events() as $event) {
                if ($callback($event) === false) {
                    break;
                }
            }
        } finally {
            $this->disconnect();
        }
    }

    /**
     * Yield folder selection and server response events without fetching messages.
     *
     * @return Generator<int, EventInterface>
     */
    protected function events(): Generator
    {
        $mailbox = $this->folder->mailbox();

        while (is_numeric($seconds = value($this->timeout)) && $seconds > 0) {
            $mailbox->capabilities()->require('IDLE');

            if (! $mailbox->selected($this->folder)) {
                yield new FolderSelected($this->folder->path(), $this->folder->select(true, ...$this->options));
            }

            $seconds = max((int) $seconds, 1);

            $session = $mailbox->connection()->idle();

            try {
                foreach ($session->responses($seconds) as $response) {
                    yield $this->toEvent($response);
                }
            } catch (ImapConnectionTimedOutException) {
                // End the timed-out IDLE command before starting another.
            } catch (ImapConnectionClosedException) {
                $this->disconnect();

                continue;
            }

            try {
                foreach ($session->finish($mailbox->config('timeout')) as $response) {
                    yield $this->toEvent($response);
                }
            } catch (ImapConnectionClosedException|ImapConnectionTimedOutException) {
                $this->disconnect();
            }
        }
    }

    /**
     * Convert an unsolicited response into a mailbox event.
     */
    protected function toEvent(UntaggedResponse $response): ResponseEvent
    {
        $event = match ($response->name()) {
            'EXISTS' => MessagesExist::class,
            'FETCH' => MessageFetched::class,
            'EXPUNGE' => MessageExpunged::class,
            'VANISHED' => MessagesVanished::class,
            default => UnknownEvent::class,
        };

        return new $event($this->folder->path(), $response);
    }

    /**
     * Close the dedicated socket without sending commands during IDLE.
     */
    protected function disconnect(): void
    {
        $mailbox = $this->folder->mailbox();

        if ($mailbox->connected()) {
            $mailbox->connection()->disconnect();
        }

        $mailbox->disconnect();
    }
}
