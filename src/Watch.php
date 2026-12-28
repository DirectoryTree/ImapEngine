<?php

namespace DirectoryTree\ImapEngine;

use Closure;
use DirectoryTree\Imap\Connection\Responses\UntaggedResponse;
use DirectoryTree\Imap\Exceptions\ImapConnectionClosedException;
use DirectoryTree\Imap\Exceptions\ImapConnectionTimedOutException;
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
        $delay = 0;

        while (is_numeric($seconds = value($this->timeout)) && $seconds > 0) {
            if ($delay) {
                $this->wait($delay);
            }

            try {
                $mailbox->capabilities()->require('IDLE');

                if (! $mailbox->selected($this->folder)) {
                    yield new FolderSelected($this->folder->path(), $this->folder->select(true, ...$this->options));
                }

                foreach ($this->responses(max((int) $seconds, 1)) as $response) {
                    yield $this->toEvent($response);
                }

                $delay = 0;
            } catch (ImapConnectionClosedException) {
                $this->disconnect();

                $delay = $delay ? min($delay * 2, 30) : 1;
            }
        }
    }

    /**
     * Wait before reconnecting to the mailbox.
     */
    protected function wait(int $seconds): void
    {
        sleep($seconds);
    }

    /**
     * Yield updates received during IDLE and while waiting for it to finish.
     *
     * @return Generator<int, UntaggedResponse>
     */
    protected function responses(int $seconds): Generator
    {
        $mailbox = $this->folder->mailbox();

        $session = $mailbox->connection()->idle();

        try {
            yield from $session->responses($seconds);
        } catch (ImapConnectionTimedOutException) {
            // End the timed-out IDLE command before starting another.
        }

        try {
            yield from $session->finish($mailbox->config('timeout'));
        } catch (ImapConnectionTimedOutException) {
            $this->disconnect();
        }
    }

    /**
     * Convert an unsolicited response into a mailbox event.
     */
    protected function toEvent(UntaggedResponse $response): ResponseEvent
    {
        $event = match ($response->name()) {
            'EXISTS' => MessagesExist::class,
            'FETCH', 'UIDFETCH' => MessageFetched::class,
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
