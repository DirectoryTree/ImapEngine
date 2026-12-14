<?php

namespace DirectoryTree\ImapEngine;

use DirectoryTree\ImapEngine\Connection\CompiledSearch;
use DirectoryTree\ImapEngine\Connection\ImapQueryBuilder;
use DirectoryTree\ImapEngine\Enums\ImapSortKey;
use DirectoryTree\ImapEngine\Enums\SortDirection;
use DirectoryTree\ImapEngine\Exceptions\ImapCapabilityException;
use DirectoryTree\ImapEngine\MessageData\FetchItemInterface;
use DirectoryTree\ImapEngine\Support\Enum;
use DirectoryTree\ImapEngine\Support\ForwardsCalls;
use Generator;
use Illuminate\Support\Traits\Conditionable;

trait QueriesMessages
{
    use Conditionable, ForwardsCalls;

    /**
     * The query builder instance.
     */
    protected ImapQueryBuilder $query;

    /**
     * The current page.
     */
    protected int $page = 1;

    /**
     * The fetch limit.
     */
    protected ?int $limit = null;

    /**
     * The items to include in message FETCH requests.
     *
     * @var array<string, FetchItemInterface>
     */
    protected array $fetchItems = [];

    /**
     * The message ordering strategy.
     */
    protected UidOrder|ImapSort $ordering;

    /**
     * The methods that should be returned from query builder.
     */
    protected array $passthru = ['toimap', 'getwheres', 'isempty'];

    /**
     * Keep the cloned query's filters and ordering independent.
     */
    public function __clone(): void
    {
        $this->query = clone $this->query;
        $this->ordering = clone $this->ordering;
    }

    /**
     * Handle dynamic method calls into the query builder.
     */
    public function __call(string $method, array $parameters): mixed
    {
        if (in_array(strtolower($method), $this->passthru)) {
            return $this->query->{$method}(...$parameters);
        }

        $this->forwardCallTo($this->query, $method, $parameters);

        return $this;
    }

    /**
     * {@inheritDoc}
     */
    public function compile(): CompiledSearch
    {
        $query = $this->query->isEmpty()
            ? (clone $this->query)->all()
            : $this->query;

        return $query->compile();
    }

    /**
     * {@inheritDoc}
     */
    public function limit(int $limit, int $page = 1): MessageQueryInterface
    {
        if ($page >= 1) {
            $this->page = $page;
        }

        $this->limit = $limit;

        return $this;
    }

    /**
     * {@inheritDoc}
     */
    public function getLimit(): ?int
    {
        return $this->limit;
    }

    /**
     * {@inheritDoc}
     */
    public function setLimit(int $limit): MessageQueryInterface
    {
        $this->limit = max($limit, 1);

        return $this;
    }

    /**
     * {@inheritDoc}
     */
    public function getPage(): int
    {
        return $this->page;
    }

    /**
     * {@inheritDoc}
     */
    public function setPage(int $page): MessageQueryInterface
    {
        $this->page = $page;

        return $this;
    }

    /**
     * {@inheritDoc}
     */
    public function with(FetchItemInterface ...$items): static
    {
        foreach ($items as $item) {
            $this->fetchItems[$item->key()] = $item;
        }

        return $this;
    }

    /**
     * {@inheritDoc}
     */
    public function without(FetchItemInterface ...$items): static
    {
        foreach ($items as $item) {
            unset($this->fetchItems[$item->key()]);
        }

        return $this;
    }

    /**
     * {@inheritDoc}
     */
    public function only(FetchItemInterface ...$items): static
    {
        $this->fetchItems = [];

        return $this->with(...$items);
    }

    /**
     * {@inheritDoc}
     */
    public function orderByUid(
        SortDirection|string $direction = SortDirection::Ascending,
    ): static {
        $this->ordering = new UidOrder(
            SortDirection::from(strtolower(Enum::value($direction))),
        );

        return $this;
    }

    /**
     * {@inheritDoc}
     */
    public function sortBy(
        ImapSortKey|string $key,
        SortDirection|string $direction = SortDirection::Ascending,
    ): static {
        $key = ImapSortKey::from(strtoupper(Enum::value($key)));

        $direction = SortDirection::from(strtolower(Enum::value($direction)));

        $criterion = new SortCriterion($key, $direction);

        if ($this->ordering instanceof ImapSort) {
            $this->ordering->add($criterion);
        } else {
            $this->ordering = new ImapSort($criterion);
        }

        return $this;
    }

    /**
     * {@inheritDoc}
     */
    public function cursor(int $chunkSize = 10): Generator
    {
        yield from $this->lazy($chunkSize);
    }

    /**
     * {@inheritDoc}
     */
    public function exists(): bool
    {
        return $this->count() > 0;
    }

    /**
     * {@inheritDoc}
     */
    public function doesntExist(): bool
    {
        return ! $this->exists();
    }

    /**
     * {@inheritDoc}
     */
    public function sole(): MessageInterface
    {
        return $this->lazy(2)->sole();
    }

    /**
     * Assert that the server can return the requested message changes.
     */
    protected function assertCanFetchChanges(bool $vanished): void
    {
        $capabilities = $this->folder->mailbox()->capabilities();

        $capabilities->require($vanished ? 'QRESYNC' : 'CONDSTORE');

        if ($vanished && ! $capabilities->enabled('QRESYNC')) {
            throw new ImapCapabilityException(
                'Enable QRESYNC before selecting a folder to request vanished messages.'
            );
        }
    }
}
