<?php

namespace DirectoryTree\ImapEngine;

use BackedEnum;
use DateTimeInterface;
use DirectoryTree\Imap\AppendResult;
use DirectoryTree\Imap\Enums\ImapIdentifier;
use DirectoryTree\Imap\Enums\ImapSortDirection;
use DirectoryTree\Imap\Enums\ImapSortKey;
use DirectoryTree\Imap\FetchItemInterface;
use DirectoryTree\Imap\FetchResult;
use DirectoryTree\ImapEngine\Collections\MessageCollection;
use DirectoryTree\ImapEngine\Connection\CompiledSearch;
use DirectoryTree\ImapEngine\Connection\ImapQueryBuilder;
use DirectoryTree\ImapEngine\Pagination\Cursor;
use DirectoryTree\ImapEngine\Pagination\CursorPaginator;
use DirectoryTree\ImapEngine\Pagination\LengthAwarePaginator;
use Generator;
use Illuminate\Support\Collection;
use Illuminate\Support\ItemNotFoundException;
use Illuminate\Support\LazyCollection;
use Illuminate\Support\MultipleItemsFoundException;

/**
 * @mixin ImapQueryBuilder
 */
interface MessageQueryInterface
{
    /**
     * Compile the search criteria, defaulting to ALL when no filters are set.
     */
    public function compile(): CompiledSearch;

    /**
     * Set the limit and page for the current query.
     */
    public function limit(int $limit, int $page = 1): MessageQueryInterface;

    /**
     * Get the set fetch limit.
     */
    public function getLimit(): ?int;

    /**
     * Set the fetch limit.
     */
    public function setLimit(int $limit): MessageQueryInterface;

    /**
     * Get the set page.
     */
    public function getPage(): int;

    /**
     * Set the page.
     */
    public function setPage(int $page): MessageQueryInterface;

    /**
     * Add items to the message FETCH request.
     */
    public function with(FetchItemInterface ...$items): static;

    /**
     * Remove items from the message FETCH request.
     */
    public function without(FetchItemInterface ...$items): static;

    /**
     * Replace the items in the message FETCH request.
     */
    public function only(FetchItemInterface ...$items): static;

    /**
     * Order messages locally by UID, replacing any server-side sort criteria.
     */
    public function orderByUid(
        ImapSortDirection|string $direction = ImapSortDirection::Ascending,
    ): static;

    /**
     * Add a server-side sort criterion using RFC 5256.
     *
     * Subsequent calls are used as tie-breakers in the order they are added.
     */
    public function sortBy(
        ImapSortKey|string $key,
        ImapSortDirection|string $direction = ImapSortDirection::Ascending,
    ): static;

    /**
     * Count all available messages matching the current search criteria.
     */
    public function count(): int;

    /**
     * Determine if any messages match the current search criteria.
     */
    public function exists(): bool;

    /**
     * Determine if no messages match the current search criteria.
     */
    public function doesntExist(): bool;

    /**
     * Get the first message in the resulting collection.
     */
    public function first(): ?MessageInterface;

    /**
     * Get the first message in the resulting collection or throw an exception.
     */
    public function firstOrFail(): MessageInterface;

    /**
     * Get the sole message matching the current search criteria.
     *
     * @throws ItemNotFoundException
     * @throws MultipleItemsFoundException
     */
    public function sole(): MessageInterface;

    /**
     * Get the messages matching the current query.
     */
    public function get(): MessageCollection;

    /**
     * Get the matching message UIDs for the current page in query order.
     *
     * @return Collection<int, int>
     */
    public function uids(): Collection;

    /**
     * Yield matching messages with at most the given number per FETCH request.
     *
     * The matching UIDs are loaded once. Query pagination is not applied.
     *
     * @return Generator<int, MessageInterface>
     */
    public function cursor(int $chunkSize = 10): Generator;

    /**
     * Get messages changed after the given modification sequence.
     *
     * Requesting vanished messages requires enabling QRESYNC before selecting a folder.
     */
    public function changesSince(int $modSequence, array|int $uids, bool $vanished = false): FetchResult;

    /**
     * Append a new message to the folder.
     */
    public function append(string $message, mixed $flags = null, ?DateTimeInterface $date = null): AppendResult;

    /**
     * Execute a callback over each message via a chunked query.
     */
    public function each(callable $callback, int $chunkSize = 10, int $startChunk = 1): void;

    /**
     * Execute a callback over each chunk of messages.
     */
    public function chunk(callable $callback, int $chunkSize = 10, int $startChunk = 1): void;

    /**
     * Iterate over matching messages, fetching them in chunks.
     *
     * @return LazyCollection<int, MessageInterface>
     */
    public function lazy(int $chunkSize = 10): LazyCollection;

    /**
     * Paginate the current query.
     *
     * @return LengthAwarePaginator<array-key, MessageInterface>
     */
    public function paginate(int $perPage = 5, $page = null, string $pageName = 'page'): LengthAwarePaginator;

    /**
     * Paginate by UID in newest() or oldest() order, optionally resuming a cursor.
     *
     * @return CursorPaginator<MessageInterface>
     */
    public function cursorPaginate(int $perPage = 15, Cursor|string|null $cursor = null): CursorPaginator;

    /**
     * Find a message by the given identifier type or throw an exception.
     */
    public function findOrFail(int $id, ImapIdentifier $identifier = ImapIdentifier::Uid): MessageInterface;

    /**
     * Find a message by the given identifier type.
     */
    public function find(int $id, ImapIdentifier $identifier = ImapIdentifier::Uid): ?MessageInterface;

    /**
     * Destroy the given messages.
     */
    public function destroy(array|int $uids, bool $expunge = false): void;

    /**
     * Add or remove a flag from all messages matching the current query.
     *
     * @param  string  $operation  '+'|'-'
     * @return int The number of messages affected.
     */
    public function flag(BackedEnum|string $flag, string $operation, bool $expunge = false): int;

    /**
     * Mark all messages matching the current query as read.
     *
     * @return int The number of messages affected.
     */
    public function markRead(): int;

    /**
     * Mark all messages matching the current query as unread.
     *
     * @return int The number of messages affected.
     */
    public function markUnread(): int;

    /**
     * Mark all messages matching the current query as flagged.
     *
     * @return int The number of messages affected.
     */
    public function markFlagged(): int;

    /**
     * Unmark all messages matching the current query as flagged.
     *
     * @return int The number of messages affected.
     */
    public function unmarkFlagged(): int;

    /**
     * Delete all messages matching the current query.
     *
     * @return int The number of messages affected.
     */
    public function delete(bool $expunge = false): int;

    /**
     * Move all messages matching the current query to the given folder.
     * The expunge option only applies when falling back to copy and delete.
     *
     * @return int The number of messages affected.
     */
    public function move(string $folder, bool $expunge = false): int;

    /**
     * Copy all messages matching the current query to the given folder.
     *
     * @return int The number of messages affected.
     */
    public function copy(string $folder): int;
}
