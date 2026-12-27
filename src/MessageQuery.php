<?php

namespace DirectoryTree\ImapEngine;

use BackedEnum;
use DateTimeInterface;
use DirectoryTree\Imap\AppendResult;
use DirectoryTree\Imap\Enums\ImapIdentifier;
use DirectoryTree\Imap\Enums\ImapSortDirection;
use DirectoryTree\Imap\Exceptions\ImapCapabilityException;
use DirectoryTree\Imap\Fetch\ChangedSince;
use DirectoryTree\Imap\FetchedMessageData;
use DirectoryTree\Imap\FetchItemInterface;
use DirectoryTree\Imap\FetchResult;
use DirectoryTree\Imap\ImapSort;
use DirectoryTree\Imap\SearchResult;
use DirectoryTree\Imap\Support\SequenceSet;
use DirectoryTree\ImapEngine\Collections\MessageCollection;
use DirectoryTree\ImapEngine\Connection\ImapQueryBuilder;
use DirectoryTree\ImapEngine\Enums\ImapFlag;
use DirectoryTree\ImapEngine\Pagination\Cursor;
use DirectoryTree\ImapEngine\Pagination\CursorPaginator;
use DirectoryTree\ImapEngine\Pagination\LengthAwarePaginator;
use DirectoryTree\ImapEngine\Support\Enum;
use DirectoryTree\ImapEngine\Support\FolderPath;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\ItemNotFoundException;
use Illuminate\Support\LazyCollection;
use InvalidArgumentException;

/**
 * @mixin ImapQueryBuilder
 */
class MessageQuery implements MessageQueryInterface
{
    use QueriesMessages;

    /**
     * Constructor.
     */
    public function __construct(
        protected FolderInterface $folder,
        protected ImapQueryBuilder $query,
    ) {
        $this->ordering = new UidOrder(ImapSortDirection::Descending);
    }

    /**
     * Count all available messages matching the current search criteria.
     */
    public function count(): int
    {
        $result = $this->search(return: ['COUNT']);

        return $result->count() ?? iterator_count($result->identifiers());
    }

    /**
     * Get the first message in the resulting collection.
     */
    public function first(): ?MessageInterface
    {
        try {
            return $this->firstOrFail();
        } catch (ItemNotFoundException) {
            return null;
        }
    }

    /**
     * Get the first message in the resulting collection or throw an exception.
     */
    public function firstOrFail(): MessageInterface
    {
        return $this->limit(1)->get()->firstOrFail();
    }

    /**
     * Get the messages matching the current query.
     */
    public function get(): MessageCollection
    {
        return $this->process($this->matchingUids());
    }

    /**
     * {@inheritDoc}
     */
    public function uids(): Collection
    {
        return $this->pageUids($this->matchingUids())->values();
    }

    /**
     * {@inheritDoc}
     */
    public function changesSince(int $modSequence, array|int $uids, bool $vanished = false): FetchResult
    {
        if ($uids === []) {
            return new FetchResult;
        }

        $this->assertCanFetchChanges($vanished);

        $items = array_map(
            fn (FetchItemInterface $item) => $item->toImap(),
            $this->items,
        );

        if (empty($items)) {
            $items[] = MessageData::flags()->toImap();
        }

        return $this->folder->connection(refresh: true)->fetch(
            $uids, $items, modifiers: new ChangedSince($modSequence, $vanished),
        );
    }

    /**
     * Append a new message to the folder.
     */
    public function append(string $message, mixed $flags = null, ?DateTimeInterface $date = null): AppendResult
    {
        $mailbox = $this->folder->mailbox();

        return $mailbox->connection()->append(
            FolderPath::encode($mailbox, $this->folder->path()),
            $message,
            (array) Enum::values($flags),
            $date,
        );
    }

    /**
     * Execute a callback over each chunk of messages.
     */
    public function chunk(callable $callback, int $chunkSize = 10, int $startChunk = 1): void
    {
        $uids = $this->order($this->matchingUids());
        $total = $uids->count();

        foreach ($this->chunks($uids, $chunkSize, $startChunk) as $page => $chunk) {
            $messages = $this->load($chunk);

            if ($messages->isEmpty()) {
                continue;
            }

            $messages->total($total);

            if ($callback($messages, $page) === false) {
                break;
            }
        }
    }

    /**
     * {@inheritDoc}
     */
    public function lazy(int $chunkSize = 10): LazyCollection
    {
        return new LazyCollection(function () use ($chunkSize) {
            $uids = $this->order($this->matchingUids());

            foreach ($this->chunks($uids, $chunkSize) as $chunk) {
                foreach ($this->load($chunk) as $message) {
                    yield $message;
                }
            }
        });
    }

    /**
     * Paginate the current query.
     */
    public function paginate(int $perPage = 5, $page = null, string $pageName = 'page'): LengthAwarePaginator
    {
        $page ??= $this->resolveCurrentPage($pageName);

        if ($page > 0) {
            $this->page = (int) $page;
        }

        $this->limit = $perPage;

        return $this->get()->paginate($perPage, $this->page, $pageName, true);
    }

    /**
     * Paginate by stable UIDs, retaining the boundary before fetching content.
     *
     * @return CursorPaginator<MessageInterface>
     */
    public function cursorPaginate(int $perPage = 15, Cursor|string|null $cursor = null): CursorPaginator
    {
        if ($perPage < 1 || ! $this->ordering instanceof UidOrder) {
            throw new InvalidArgumentException('Cursor pagination requires a positive page size and UID fetch order.');
        }

        if (is_string($cursor)) {
            $cursor = Cursor::fromEncoded($cursor);
        }

        $mailbox = $this->folder->mailbox()->fingerprint();
        $folder = $this->folder->path();
        $status = $this->folder->status();
        $uidValidity = (int) $status['UIDVALIDITY'];

        $cursor?->assertMatches($mailbox, $folder, $uidValidity, $this->ordering->direction->value);

        $maxUid = $cursor?->maxUid ?? (int) $status['UIDNEXT'] - 1;
        $from = $this->ordering->direction === ImapSortDirection::Ascending ? ($cursor?->uid ?? 0) + 1 : 1;
        $to = $this->ordering->direction === ImapSortDirection::Descending ? ($cursor?->uid ?? $maxUid + 1) - 1 : $maxUid;

        if ($from > $to) {
            return new CursorPaginator(new MessageCollection);
        }

        $query = (clone $this)->uid($from, $to);

        $uids = $query->order($query->matchingUids());

        $selected = $uids->take($perPage);

        $next = $uids->count() > $perPage ? new Cursor(
            mailbox: $mailbox,
            folder: $folder,
            uid: (int) $selected->last(),
            maxUid: $maxUid,
            uidValidity: $uidValidity,
            direction: $this->ordering->direction->value,
        ) : null;

        // The cursor advances past the selected UIDs even if some disappear during FETCH.
        return new CursorPaginator($query->load($selected), $next);
    }

    /**
     * Find a message by the given identifier type or throw an exception.
     */
    public function findOrFail(int $id, ImapIdentifier $identifier = ImapIdentifier::Uid): MessageInterface
    {
        return $this->find($id, $identifier) ?? throw new ItemNotFoundException;
    }

    /**
     * Find a message by the given identifier type.
     */
    public function find(int $id, ImapIdentifier $identifier = ImapIdentifier::Uid): ?MessageInterface
    {
        $uid = $this->resolveUid($id, $identifier);

        return is_null($uid) ? null : $this->process(new Collection([$uid]))->first();
    }

    /**
     * Destroy the given messages.
     */
    public function destroy(array|int $uids, bool $expunge = false): void
    {
        $this->flagUids((array) $uids, ImapFlag::Deleted, '+', $expunge);
    }

    /**
     * {@inheritDoc}
     */
    public function flag(BackedEnum|string $flag, string $operation, bool $expunge = false): int
    {
        $uids = $this->search()->identifiers()->all();

        if (empty($uids)) {
            return 0;
        }

        $this->flagUids($uids, $flag, $operation, $expunge);

        return count($uids);
    }

    /**
     * {@inheritDoc}
     */
    public function markRead(): int
    {
        return $this->flag(ImapFlag::Seen, '+');
    }

    /**
     * {@inheritDoc}
     */
    public function markUnread(): int
    {
        return $this->flag(ImapFlag::Seen, '-');
    }

    /**
     * {@inheritDoc}
     */
    public function markFlagged(): int
    {
        return $this->flag(ImapFlag::Flagged, '+');
    }

    /**
     * {@inheritDoc}
     */
    public function unmarkFlagged(): int
    {
        return $this->flag(ImapFlag::Flagged, '-');
    }

    /**
     * {@inheritDoc}
     */
    public function delete(bool $expunge = false): int
    {
        return $this->flag(ImapFlag::Deleted, '+', $expunge);
    }

    /**
     * {@inheritDoc}
     */
    public function move(string $folder, bool $expunge = false): int
    {
        $uids = $this->search()->identifiers()->all();

        if (empty($uids)) {
            return 0;
        }

        $mailbox = $this->folder->mailbox();
        $capabilities = $mailbox->capabilities();
        $destination = FolderPath::encode($mailbox, $folder);

        if ($capabilities->isSupported('MOVE')) {
            $this->folder->connection()->move($uids, $destination);
        } elseif ($capabilities->isSupported('UIDPLUS')) {
            $this->folder->connection()->copy($uids, $destination);

            $this->destroy($uids, $expunge);
        } else {
            throw new ImapCapabilityException(
                'Unable to move messages. IMAP server does not support MOVE or UIDPLUS capabilities'
            );
        }

        return count($uids);
    }

    /**
     * {@inheritDoc}
     */
    public function copy(string $folder): int
    {
        $uids = $this->search()->identifiers()->all();

        if (empty($uids)) {
            return 0;
        }

        $destination = FolderPath::encode($this->folder->mailbox(), $folder);

        $this->folder->connection()->copy($uids, $destination);

        return count($uids);
    }

    /**
     * Update the given messages and optionally expunge only those UIDs.
     */
    protected function flagUids(array $uids, BackedEnum|string $flag, string $operation, bool $expunge): void
    {
        if ($expunge) {
            $this->folder->mailbox()->capabilities()->require('UIDPLUS');
        }

        $this->folder->connection()->store($uids, Enum::value($flag), mode: $operation);

        if ($expunge) {
            $this->folder->expunge($uids);
        }
    }

    /**
     * Load the current page and retain the full match count for pagination.
     */
    protected function process(Collection $uids): MessageCollection
    {
        $messages = $this->load($this->pageUids($uids));

        $messages->total($uids->count());

        return $messages;
    }

    /**
     * Resolve the requested page from Laravel or a standalone PHP request.
     */
    protected function resolveCurrentPage(string $pageName): int
    {
        $query = class_exists(Paginator::class) ? Paginator::resolveQueryString($_GET) : $_GET;

        $page = $query[$pageName] ?? null;

        return is_scalar($page) ? (int) $page : 0;
    }

    /**
     * Get the UIDs for the current page in query order.
     */
    protected function pageUids(Collection $uids): Collection
    {
        return $this->order($uids)->forPage($this->page, $this->limit);
    }

    /**
     * Load the selected messages in UID list order, skipping any that disappeared.
     */
    protected function load(Collection $uids): MessageCollection
    {
        $messages = MessageCollection::make();

        if ($uids->isEmpty()) {
            return $messages;
        }

        $responses = $this->fetch($uids->values());

        foreach ($uids as $uid) {
            if (! isset($responses[$uid])) {
                continue;
            }

            $messages->push(new Message($this->folder, $responses[$uid]));
        }

        return $messages;
    }

    /**
     * Order message identifiers before pagination or chunking.
     */
    protected function order(Collection $uids): Collection
    {
        if ($this->ordering instanceof ImapSort) {
            return $uids;
        }

        return match ($this->ordering->direction) {
            ImapSortDirection::Ascending => $uids->sort(SORT_NUMERIC),
            ImapSortDirection::Descending => $uids->sortDesc(SORT_NUMERIC),
        };
    }

    /**
     * Fetch message data keyed by UID.
     *
     * @return Collection<int, FetchedMessageData>
     */
    protected function fetch(Collection $uids): Collection
    {
        $items = array_map(
            fn (FetchItemInterface $item) => $item->toImap(),
            $this->items,
        );

        if (empty($items)) {
            return $uids->mapWithKeys(fn (string|int $uid) => [
                $uid => new FetchedMessageData(['UID' => (int) $uid]),
            ]);
        }

        $result = $this->folder->connection()->fetch($uids->all(), $items);

        return collect($result->messages())->keyBy(fn (FetchedMessageData $data): int => $data->uid());
    }

    /**
     * Look up matching UIDs using the configured search or server-side sort.
     */
    protected function matchingUids(): Collection
    {
        $result = match (true) {
            $this->ordering instanceof UidOrder => $this->search(),
            $this->ordering instanceof ImapSort => $this->sort(),
        };

        return collect($result->identifiers());
    }

    /**
     * Execute an IMAP search request.
     *
     * @param  list<string>  $return
     */
    protected function search(array $return = []): SearchResult
    {
        $compiled = $this->compile();

        $criteria = $compiled->criteria();
        $charset = $compiled->charset;

        if ($charset !== null && $this->folder->mailbox()->capabilities()->usesUtf8()) {
            $charset = null;
        }

        $connection = $this->folder->connection(refresh: true);

        if ($return && ! $connection->capabilities()->isSupported('ESEARCH')) {
            $return = [];
        }

        return $connection->search($criteria, $charset, return: $return);
    }

    /**
     * Execute an IMAP UID SORT request using RFC 5256.
     */
    protected function sort(): SearchResult
    {
        $this->folder->mailbox()->capabilities()->require('SORT');

        $criteria = $this->compile()->criteria();

        return $this->folder->connection(refresh: true)->sort($this->ordering, $criteria);
    }

    /**
     * Resolve the UID for a single message lookup.
     */
    protected function resolveUid(int $id, ImapIdentifier $identifier): ?int
    {
        $connection = $this->folder->connection(refresh: true);

        if ($identifier === ImapIdentifier::SequenceNumber) {
            if ($connection->capabilities()->isEnabled('UIDONLY')) {
                throw new InvalidArgumentException('Message sequence numbers cannot be used after enabling UIDONLY.');
            }

            $result = $connection->search([SequenceSet::format($id)]);

            return Arr::first($result->identifiers());
        }

        // Fetching the requested attributes by UID also confirms the message exists.
        if ($this->items) {
            return $id;
        }

        return $connection->fetch($id, 'UID')->messages()->first()?->uid();
    }
}
