<?php

namespace DirectoryTree\ImapEngine;

use Closure;
use DirectoryTree\Imap\Connection\ConnectionInterface;
use DirectoryTree\Imap\ExpungeResult;
use DirectoryTree\Imap\Selection\OptionInterface;
use DirectoryTree\Imap\SelectionResult;
use DirectoryTree\ImapEngine\Connection\ImapQueryBuilder;
use DirectoryTree\ImapEngine\Support\FolderPath;
use Illuminate\Contracts\Support\Arrayable;
use JsonSerializable;

class Folder implements Arrayable, FolderInterface, JsonSerializable
{
    use ComparesFolders;

    /**
     * The folder's cached attributes and hierarchy delimiter.
     */
    protected ?FolderMetadata $metadata;

    /**
     * Constructor.
     */
    public function __construct(
        protected Mailbox $mailbox,
        protected string $path,
        array $attributes = [],
        string $delimiter = '/',
    ) {
        $this->metadata = new FolderMetadata($attributes, $delimiter);
    }

    /**
     * Create a folder from its UTF-8 path and load its metadata on demand.
     */
    public static function lazy(Mailbox $mailbox, string $path): static
    {
        $folder = new static($mailbox, $path);

        $folder->metadata = null;

        return $folder;
    }

    /**
     * Give the cloned folder its own mailbox connection.
     */
    public function __clone(): void
    {
        $this->mailbox = clone $this->mailbox;
    }

    /**
     * Get the folder's mailbox.
     */
    public function mailbox(): Mailbox
    {
        return $this->mailbox;
    }

    /**
     * {@inheritDoc}
     */
    public function connection(bool $refresh = false): ConnectionInterface
    {
        $connection = $this->mailbox->connection();

        if ($refresh && $this->mailbox->selected($this)) {
            $connection->noop();
        } else {
            $this->select();
        }

        return $connection;
    }

    /**
     * {@inheritDoc}
     */
    public function path(): string
    {
        return $this->path;
    }

    /**
     * Get the folder attributes.
     *
     * @return string[]
     */
    public function attributes(): array
    {
        return $this->getMetadata()->attributes;
    }

    /**
     * {@inheritDoc}
     */
    public function delimiter(): string
    {
        return $this->getMetadata()->delimiter;
    }

    /**
     * {@inheritDoc}
     */
    public function name(): string
    {
        if ($this->path === 'INBOX') {
            return $this->path;
        }

        return last(explode($this->delimiter(), $this->path));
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
    public function messages(): MessageQuery
    {
        return new MessageQuery($this, new ImapQueryBuilder);
    }

    /**
     * {@inheritDoc}
     */
    public function events(callable $callback, callable|int $timeout = 300, OptionInterface ...$options): void
    {
        // Normalize timeout into a closure.
        if (is_callable($timeout) && ! $timeout instanceof Closure) {
            $timeout = $timeout(...);
        }

        (new Watch(clone $this, $timeout, $options))->await($callback);
    }

    /**
     * {@inheritDoc}
     */
    public function idle(callable $callback, ?callable $query = null, callable|int $timeout = 300, OptionInterface ...$options): void
    {
        (new Idle($this))->await($callback, $query, $timeout, ...$options);
    }

    /**
     * {@inheritDoc}
     */
    public function poll(callable $callback, ?callable $query = null, callable|int $frequency = 60): void
    {
        if (is_callable($frequency) && ! $frequency instanceof Closure) {
            $frequency = $frequency(...);
        }

        (new Poll(clone $this, $frequency))->start($callback, $query);
    }

    /**
     * {@inheritDoc}
     */
    public function move(string $newPath): void
    {
        $this->mailbox->connection()->rename(
            $this->getEncodedPath(),
            FolderPath::encode($this->mailbox, $newPath),
        );

        $this->path = $newPath;
    }

    /**
     * {@inheritDoc}
     */
    public function select(bool $force = false, OptionInterface ...$options): SelectionResult
    {
        return $this->mailbox->select($this, $force, ...$options);
    }

    /**
     * {@inheritDoc}
     */
    public function examine(OptionInterface ...$options): SelectionResult
    {
        return $this->mailbox->examine($this, ...$options);
    }

    /**
     * {@inheritDoc}
     */
    public function quota(): array
    {
        $this->mailbox->capabilities()->require('QUOTA');

        $responses = $this->mailbox->connection()->getQuotaRoot($this->getEncodedPath());

        $values = [];

        foreach ($responses->untagged('QUOTA') as $response) {
            $resource = $response->tokenAt(2);

            $tokens = $response->tokenAt(3)->tokens();

            for ($i = 0; $i + 2 < count($tokens); $i += 3) {
                $values[$resource->value][$tokens[$i]->value] = [
                    'usage' => (int) $tokens[$i + 1]->value,
                    'limit' => (int) $tokens[$i + 2]->value,
                ];
            }
        }

        return $values;
    }

    /**
     * {@inheritDoc}
     */
    public function status(): array
    {
        $response = $this->mailbox->connection()->status($this->getEncodedPath());

        $tokens = $response->tokenAt(3)->tokens();

        $values = [];

        // Tokens are expected to alternate between keys and values.
        for ($i = 0; $i < count($tokens); $i += 2) {
            $values[$tokens[$i]->value] = $tokens[$i + 1]->value;
        }

        return $values;
    }

    /**
     * {@inheritDoc}
     */
    public function expunge(array|int|null $uids = null): ExpungeResult
    {
        return $this->connection()->expunge($uids);
    }

    /**
     * {@inheritDoc}
     */
    public function delete(): void
    {
        $this->mailbox->connection()->delete($this->getEncodedPath());
    }

    /**
     * Get the array representation of the folder.
     */
    public function toArray(): array
    {
        return [
            'path' => $this->path,
            'attributes' => $this->attributes(),
            'delimiter' => $this->delimiter(),
        ];
    }

    /**
     * Get the JSON representation of the folder.
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    /**
     * Get the folder path for the current IMAP session.
     */
    protected function getEncodedPath(): string
    {
        return FolderPath::encode($this->mailbox, $this->path);
    }

    /**
     * Get the folder's metadata, loading it on first access.
     */
    protected function getMetadata(): FolderMetadata
    {
        return $this->metadata ??= FolderMetadata::from(
            $this->mailbox->folders()->findOrFail($this->path)
        );
    }
}
