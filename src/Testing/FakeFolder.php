<?php

namespace DirectoryTree\ImapEngine\Testing;

use DirectoryTree\Imap\Connection\ConnectionInterface;
use DirectoryTree\Imap\Exceptions\Exception;
use DirectoryTree\Imap\ExpungeResult;
use DirectoryTree\Imap\Selection\OptionInterface;
use DirectoryTree\Imap\SelectionResult;
use DirectoryTree\ImapEngine\Collections\MessageCollection;
use DirectoryTree\ImapEngine\ComparesFolders;
use DirectoryTree\ImapEngine\FolderInterface;
use DirectoryTree\ImapEngine\Idle\Events\EventInterface;
use DirectoryTree\ImapEngine\Idle\Events\FolderSelected;
use DirectoryTree\ImapEngine\MailboxInterface;
use DirectoryTree\ImapEngine\MessageQueryInterface;
use InvalidArgumentException;

class FakeFolder implements FolderInterface
{
    use ComparesFolders;

    /**
     * The modification sequence at which each message vanished.
     *
     * @var array<int, int>
     */
    protected array $vanished = [];

    /**
     * The mailbox events to deliver while idling.
     *
     * @var EventInterface[]
     */
    protected array $idleEvents = [];

    /**
     * The next UID assigned to an appended message.
     */
    protected int $uidNext;

    /**
     * Constructor.
     */
    public function __construct(
        protected string $path = '',
        protected array $attributes = [],
        protected MessageCollection $messages = new MessageCollection,
        protected string $delimiter = '/',
        protected ?MailboxInterface $mailbox = null,
    ) {
        $this->messages = clone $messages;
        $this->uidNext = ($messages->max(fn (FakeMessage $message) => $message->uid()) ?? 0) + 1;
    }

    /**
     * Keep the cloned folder's message collection independent.
     */
    public function __clone(): void
    {
        $this->messages = clone $this->messages;
    }

    /**
     * {@inheritDoc}
     */
    public function mailbox(): MailboxInterface
    {
        return $this->mailbox ?? throw new Exception('Folder has no mailbox.');
    }

    /**
     * {@inheritDoc}
     */
    public function connection(bool $refresh = false): ConnectionInterface
    {
        $this->select();

        return $this->mailbox()->connection();
    }

    /**
     * {@inheritDoc}
     */
    public function path(): string
    {
        return $this->path;
    }

    /**
     * {@inheritDoc}
     */
    public function attributes(): array
    {
        return $this->attributes;
    }

    /**
     * {@inheritDoc}
     */
    public function delimiter(): string
    {
        return $this->delimiter;
    }

    /**
     * {@inheritDoc}
     */
    public function name(): string
    {
        return last(explode($this->delimiter, $this->path));
    }

    /**
     * {@inheritDoc}
     */
    public function is(FolderInterface $folder): bool
    {
        return $this->isSameFolder($this, $folder);
    }

    /**
     * {@inheritDoc}
     */
    public function messages(): MessageQueryInterface
    {
        return new FakeMessageQuery($this);
    }

    /**
     * {@inheritDoc}
     */
    public function events(callable $callback, callable|int $timeout = 300, OptionInterface ...$options): void
    {
        if (! is_numeric($seconds = is_callable($timeout) ? $timeout() : $timeout) || $seconds <= 0) {
            return;
        }

        $selection = new FolderSelected($this->path, $this->select(true, ...$options));

        foreach ([$selection, ...$this->idleEvents] as $event) {
            if ($callback($event) === false) {
                break;
            }
        }
    }

    /**
     * {@inheritDoc}
     */
    public function idle(callable $callback, ?callable $query = null, callable|int $timeout = 300, OptionInterface ...$options): void
    {
        if (! is_numeric($seconds = is_callable($timeout) ? $timeout() : $timeout) || $seconds <= 0) {
            return;
        }

        $this->select(true, ...$options);

        $messages = $this->messages();
        $messages = $query ? $query($messages) : $messages;

        foreach ($messages->orderByUid()->cursor() as $message) {
            if ($callback($message) === false) {
                break;
            }
        }
    }

    /**
     * {@inheritDoc}
     */
    public function poll(callable $callback, ?callable $query = null, callable|int $frequency = 60): void
    {
        if (! is_numeric($seconds = is_callable($frequency) ? $frequency() : $frequency) || $seconds <= 0) {
            return;
        }

        $messages = $this->messages();
        $messages = $query ? $query($messages) : $messages;

        foreach ($messages->orderByUid()->cursor() as $message) {
            if ($callback($message) === false) {
                break;
            }
        }
    }

    /**
     * {@inheritDoc}
     */
    public function move(string $newPath): void
    {
        // Do nothing.
    }

    /**
     * {@inheritDoc}
     */
    public function select(bool $force = false, OptionInterface ...$options): SelectionResult
    {
        return $this->mailbox?->select($this, $force, ...$options) ?? new SelectionResult;
    }

    /**
     * {@inheritDoc}
     */
    public function examine(OptionInterface ...$options): SelectionResult
    {
        return $this->mailbox?->examine($this, ...$options) ?? new SelectionResult;
    }

    /**
     * {@inheritDoc}
     */
    public function status(): array
    {
        return [];
    }

    /**
     * {@inheritDoc}
     */
    public function expunge(array|int|null $uids = null): ExpungeResult
    {
        return new ExpungeResult;
    }

    /**
     * {@inheritDoc}
     */
    public function quota(): array
    {
        return [
            $this->path => [
                'STORAGE' => [
                    'usage' => 0,
                    'limit' => 0,
                ],
                'MESSAGE' => [
                    'usage' => 0,
                    'limit' => 0,
                ],
            ],
        ];
    }

    /**
     * {@inheritDoc}
     */
    public function delete(): void
    {
        // Do nothing.
    }

    /**
     * Set the folder's path.
     */
    public function setPath(string $path): FakeFolder
    {
        $this->path = $path;

        return $this;
    }

    /**
     * Set the folder's attributes.
     */
    public function setAttributes(array $attributes): FakeFolder
    {
        $this->attributes = $attributes;

        return $this;
    }

    /**
     * Set the folder's mailbox.
     */
    public function setMailbox(MailboxInterface $mailbox): FakeFolder
    {
        $this->mailbox = $mailbox;

        return $this;
    }

    /**
     * Set the folder's fake messages.
     */
    public function setMessages(MessageCollection $messages): FakeFolder
    {
        $this->messages = clone $messages;

        foreach ($messages as $message) {
            $this->uidNext = max($this->uidNext, $message->uid() + 1);
        }

        return $this;
    }

    /**
     * Set the events delivered after the initial folder selection.
     *
     * @param  EventInterface[]  $events
     */
    public function setIdleEvents(array $events): FakeFolder
    {
        $this->idleEvents = $events;

        return $this;
    }

    /**
     * Get the folder's fake messages.
     */
    public function getMessages(): MessageCollection
    {
        return clone $this->messages;
    }

    /**
     * Look up a message in mailbox order, independent of the query's sort order.
     */
    public function getMessageBySequenceNumber(int $number): ?FakeMessage
    {
        if ($this->mailbox?->capabilities()->isEnabled('UIDONLY')) {
            throw new InvalidArgumentException('Message sequence numbers cannot be used after enabling UIDONLY.');
        }

        return $this->messages
            ->sortBy(fn (FakeMessage $message) => $message->uid())
            ->values()
            ->get($number - 1);
    }

    /**
     * Add a fake message to the folder.
     */
    public function addMessage(FakeMessage $message): void
    {
        $this->messages->push($message);
        $this->uidNext = max($this->uidNext, $message->uid() + 1);
    }

    /**
     * Get and increment the next message UID.
     */
    public function nextUid(): int
    {
        return $this->uidNext++;
    }

    /**
     * Record a message as vanished at the given modification sequence.
     */
    public function vanish(int $uid, int $modSequence): FakeFolder
    {
        $this->messages = $this->messages
            ->reject(fn (FakeMessage $message) => $message->uid() === $uid)
            ->values();

        $this->vanished[$uid] = $modSequence;
        $this->uidNext = max($this->uidNext, $uid + 1);

        return $this;
    }

    /**
     * Get the requested message UIDs that vanished after the checkpoint.
     *
     * @param  int[]  $uids
     * @return int[]
     */
    public function vanishedSince(int $modSequence, array $uids): array
    {
        return array_keys(array_filter(
            $this->vanished,
            fn (int $vanishedAt, int $uid) => $vanishedAt > $modSequence
                && in_array($uid, $uids, true),
            ARRAY_FILTER_USE_BOTH,
        ));
    }

    /**
     * Set the folder's delimiter.
     */
    public function setDelimiter(string $delimiter = '/'): FakeFolder
    {
        $this->delimiter = $delimiter;

        return $this;
    }
}
