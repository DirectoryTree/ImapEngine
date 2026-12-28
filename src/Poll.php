<?php

namespace DirectoryTree\ImapEngine;

use Closure;
use DirectoryTree\Imap\Exceptions\Exception;
use DirectoryTree\Imap\Exceptions\ImapConnectionClosedException;
use Generator;

class Poll
{
    use TracksMessageArrivals;

    /**
     * Create a poller for a folder on a dedicated connection.
     */
    public function __construct(
        protected FolderInterface $folder,
        protected Closure|int $frequency,
    ) {}

    /**
     * Poll for new messages at a given frequency.
     *
     * @param  callable(MessageInterface): mixed  $callback
     * @param  (callable(MessageQueryInterface): MessageQueryInterface)|null  $query
     */
    public function start(callable $callback, ?callable $query = null): void
    {
        try {
            foreach ($this->messages($query) as $message) {
                if ($callback($message) === false) {
                    break;
                }
            }
        } finally {
            $this->disconnect();
        }
    }

    /**
     * Yield arrivals, reconnecting when the polling connection is lost.
     *
     * @return Generator<int, MessageInterface>
     */
    protected function messages(?callable $query): Generator
    {
        try {
            $this->select();
        } catch (ImapConnectionClosedException) {
            $this->reconnect();
        }

        while ($frequency = $this->getNextFrequency()) {
            try {
                $this->select();

                yield from $this->arrivals($query);
            } catch (ImapConnectionClosedException) {
                $this->reconnect();
            }

            sleep($frequency);
        }
    }

    /**
     * Select the folder and reset the arrival cursor when UID validity changes.
     */
    protected function select(): void
    {
        $this->resume($this->folder->select(true));
    }

    /**
     * Reconnect and resume polling the selected folder.
     */
    protected function reconnect(): void
    {
        $this->folder->mailbox()->reconnect();

        $this->select();
    }

    /**
     * Disconnect the client.
     */
    protected function disconnect(): void
    {
        try {
            $this->folder->mailbox()->disconnect();
        } catch (Exception) {
            // Do nothing.
        }
    }

    /**
     * Get the next frequency in seconds.
     */
    protected function getNextFrequency(): int|false
    {
        if (is_numeric($seconds = value($this->frequency))) {
            return abs((int) $seconds);
        }

        return false;
    }
}
