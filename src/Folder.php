<?php

namespace DirectoryTree\ImapEngine;

use Closure;
use DirectoryTree\ImapEngine\Connection\ConnectionInterface;
use DirectoryTree\ImapEngine\Connection\ImapQueryBuilder;
use DirectoryTree\ImapEngine\Selection\OptionInterface;
use DirectoryTree\ImapEngine\Selection\Result;
use DirectoryTree\ImapEngine\Support\Str;
use Illuminate\Contracts\Support\Arrayable;
use JsonSerializable;

class Folder implements Arrayable, FolderInterface, JsonSerializable
{
    use ComparesFolders;

    /**
     * Whether the folder's attributes and delimiter are available.
     */
    protected bool $metadataLoaded = true;

    /**
     * Constructor.
     */
    public function __construct(
        protected Mailbox $mailbox,
        protected string $path,
        protected array $attributes = [],
        protected string $delimiter = '/',
    ) {}

    /**
     * Create a folder from its IMAP path and load its metadata on demand.
     */
    public static function lazy(Mailbox $mailbox, string $path): static
    {
        $folder = new static($mailbox, $path);

        $folder->metadataLoaded = false;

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
     * Get the folder path.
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
        $this->loadMetadata();

        return $this->attributes;
    }

    /**
     * {@inheritDoc}
     */
    public function delimiter(): string
    {
        $this->loadMetadata();

        return $this->delimiter;
    }

    /**
     * Load the attributes and hierarchy delimiter from a single LIST response.
     */
    protected function loadMetadata(): void
    {
        if ($this->metadataLoaded) {
            return;
        }

        $folder = $this->mailbox->folders()->findOrFail(Str::fromImapUtf7($this->path));

        $this->attributes = $folder->attributes();
        $this->delimiter = $folder->delimiter();
        $this->metadataLoaded = true;
    }

    /**
     * {@inheritDoc}
     */
    public function name(): string
    {
        if ($this->path === 'INBOX') {
            return $this->path;
        }

        return Str::fromImapUtf7(
            last(explode($this->delimiter(), $this->path))
        );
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
        $this->mailbox->connection()->rename($this->path, $newPath);

        $this->path = $newPath;
    }

    /**
     * {@inheritDoc}
     */
    public function select(bool $force = false, OptionInterface ...$options): Result
    {
        return $this->mailbox->select($this, $force, ...$options);
    }

    /**
     * {@inheritDoc}
     */
    public function examine(OptionInterface ...$options): Result
    {
        return $this->mailbox->examine($this, ...$options);
    }

    /**
     * {@inheritDoc}
     */
    public function quota(): array
    {
        $this->mailbox->capabilities()->require('QUOTA');

        $responses = $this->mailbox->connection()->getQuotaRoot($this->path);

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
        $response = $this->mailbox->connection()->status($this->path);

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
        return ExpungeResult::fromResponses($this->connection()->expunge($uids));
    }

    /**
     * {@inheritDoc}
     */
    public function delete(): void
    {
        $this->mailbox->connection()->delete($this->path);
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
}
