<?php

namespace DirectoryTree\ImapEngine;

use BackedEnum;
use DateTimeInterface;
use DirectoryTree\ImapEngine\Collections\MessageCollection;
use DirectoryTree\ImapEngine\Connection\ConnectionInterface;
use DirectoryTree\ImapEngine\Connection\ImapQueryBuilder;
use DirectoryTree\ImapEngine\Connection\Tokens\Token;
use DirectoryTree\ImapEngine\Enums\ImapFlag;
use DirectoryTree\ImapEngine\Enums\ImapIdentifier;
use DirectoryTree\ImapEngine\Enums\SortDirection;
use DirectoryTree\ImapEngine\Exceptions\ImapCapabilityException;
use DirectoryTree\ImapEngine\Exceptions\ImapCommandException;
use DirectoryTree\ImapEngine\Fetch\ChangedSince;
use DirectoryTree\ImapEngine\MessageData\FetchItemInterface;
use DirectoryTree\ImapEngine\Pagination\Cursor;
use DirectoryTree\ImapEngine\Pagination\CursorPaginator;
use DirectoryTree\ImapEngine\Pagination\LengthAwarePaginator;
use DirectoryTree\ImapEngine\Support\Str;
use Generator;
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
        $this->ordering = new UidOrder(SortDirection::Descending);
    }

    /**
     * Count all available messages matching the current search criteria.
     */
    public function count(): int
    {
        return $this->search()->count();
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
        return $this->pageUids($this->matchingUids())
            ->values()
            ->map(fn (string|int $uid) => (int) $uid);
    }

    /**
     * {@inheritDoc}
     */
    public function changesSince(int $modSequence, array|int $uids, bool $vanished = false): FetchResult
    {
        if ($uids === []) {
            return new FetchResult;
        }

        $capability = $vanished ? 'QRESYNC' : 'CONDSTORE';

        $mailbox = $this->folder->mailbox();

        $supported = $mailbox->capabilities()->supports($capability)
            || ($capability === 'CONDSTORE' && $mailbox->capabilities()->supports('QRESYNC'));

        if (! $supported) {
            throw new ImapCapabilityException(
                "Unable to fetch message changes. IMAP server does not support $capability capability."
            );
        }

        if ($vanished && ! $mailbox->capabilities()->enabled('QRESYNC')) {
            throw new ImapCapabilityException(
                'Enable QRESYNC before selecting a folder to request vanished messages.'
            );
        }

        $items = array_map(
            fn (FetchItemInterface $item) => $item->toImap(),
            $this->fetchItems,
        );

        if (empty($items)) {
            $items[] = MessageData::flags()->toImap();
        }

        return $this->connection()->fetch($uids, $items, modifiers: new ChangedSince($modSequence, $vanished));
    }

    /**
     * Append a new message to the folder.
     */
    public function append(string $message, mixed $flags = null, ?DateTimeInterface $date = null): AppendResult
    {
        return $this->connection()->append(
            $this->folder->path(), $message, (array) Str::enums($flags), $date,
        );
    }

    /**
     * Execute a callback over each message via a chunked query.
     */
    public function each(callable $callback, int $chunkSize = 10, int $startChunk = 1): void
    {
        $this->chunk(function (MessageCollection $messages) use ($callback) {
            foreach ($messages as $key => $message) {
                if ($callback($message, $key) === false) {
                    return false;
                }
            }
        }, $chunkSize, $startChunk);
    }

    /**
     * Execute a callback over each chunk of messages.
     */
    public function chunk(callable $callback, int $chunkSize = 10, int $startChunk = 1): void
    {
        $uids = $this->order($this->matchingUids());
        $total = $uids->count();

        foreach ($this->chunkUids($uids, $chunkSize, $startChunk) as $page => $chunk) {
            $messages = $this->load($chunk);

            $messages->total($total);

            if ($messages->isEmpty() || $callback($messages, $page) === false) {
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
            $this->folder->select();

            $uids = $this->order($this->matchingUids());

            foreach ($this->chunkUids($uids, $chunkSize) as $chunk) {
                // The caller may switch folders between batches.
                $this->folder->select();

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
        if (is_null($page) && isset($_GET[$pageName]) && $_GET[$pageName] > 0) {
            $this->page = intval($_GET[$pageName]);
        } elseif ($page > 0) {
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
        $from = $this->ordering->direction === SortDirection::Ascending ? ($cursor?->uid ?? 0) + 1 : 1;
        $to = $this->ordering->direction === SortDirection::Descending ? ($cursor?->uid ?? $maxUid + 1) - 1 : $maxUid;

        if ($from > $to) {
            return new CursorPaginator(new MessageCollection);
        }

        // Keep the original query reusable when requesting subsequent pages.
        $query = clone $this;
        $query->query = clone $this->query;
        $query->uid($from, $to);

        $uids = $query->order($query->search());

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
        $data = $this->id($id, $identifier) ?? throw new ItemNotFoundException;

        return $this->process(new MessageCollection([$data->uid()]))->firstOrFail();
    }

    /**
     * Find a message by the given identifier type.
     */
    public function find(int $id, ImapIdentifier $identifier = ImapIdentifier::Uid): ?MessageInterface
    {
        $data = $this->id($id, $identifier);

        if (! $data) {
            return null;
        }

        return $this->process(new MessageCollection([$data->uid()]))->first();
    }

    /**
     * Destroy the given messages.
     */
    public function destroy(array|int $uids, bool $expunge = false): void
    {
        $uids = (array) $uids;

        $this->folder->mailbox()
            ->connection()
            ->store($uids, [ImapFlag::Deleted->value], mode: '+');

        if ($expunge) {
            $this->folder->expunge($uids);
        }
    }

    /**
     * {@inheritDoc}
     */
    public function flag(BackedEnum|string $flag, string $operation, bool $expunge = false): int
    {
        $uids = $this->search()->all();

        if (empty($uids)) {
            return 0;
        }

        $this->connection()->store($uids, (array) Str::enums($flag), mode: $operation);

        if ($expunge) {
            $this->folder->expunge($uids);
        }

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
        $uids = $this->search()->all();

        if (empty($uids)) {
            return 0;
        }

        $this->connection()->move($uids, $folder);

        return count($uids);
    }

    /**
     * {@inheritDoc}
     */
    public function copy(string $folder): int
    {
        $uids = $this->search()->all();

        if (empty($uids)) {
            return 0;
        }

        $this->connection()->copy($uids, $folder);

        return count($uids);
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
     * Get the UIDs for the current page in query order.
     */
    protected function pageUids(Collection $uids): Collection
    {
        return $this->order($uids)->forPage($this->page, $this->limit);
    }

    /**
     * Yield each page of UIDs in their existing order.
     *
     * @param  Collection<array-key, string|int>  $uids
     * @return Generator<int, Collection<array-key, string|int>>
     */
    protected function chunkUids(Collection $uids, int $chunkSize, int $startChunk = 1): Generator
    {
        $chunkSize = max($chunkSize, 1);
        $totalChunks = (int) ceil($uids->count() / $chunkSize);

        for ($page = max($startChunk, 1); $page <= $totalChunks; $page++) {
            yield $page => $uids->forPage($page, $chunkSize);
        }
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

            $messages->push($responses[$uid]->toMessage($this->folder));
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
            SortDirection::Ascending => $uids->sort(SORT_NUMERIC),
            SortDirection::Descending => $uids->sortDesc(SORT_NUMERIC),
        };
    }

    /**
     * Fetch a given id collection.
     */
    protected function fetch(Collection $uids): array
    {
        $fetch = array_map(
            fn (FetchItemInterface $item) => $item->toImap(),
            $this->fetchItems,
        );

        if (empty($fetch)) {
            return $uids->mapWithKeys(fn (string|int $uid) => [
                $uid => new FetchedMessageData(['UID' => (int) $uid]),
            ])->all();
        }

        $fetched = (new Collection($this->connection()->fetch($uids->all(), $fetch)->messages()))
            ->keyBy(fn (FetchedMessageData $data) => $data->uid());

        return $uids
            ->map(fn (string|int $uid) => $fetched->get($uid))
            ->filter()
            ->mapWithKeys(fn (FetchedMessageData $data) => [$data->uid() => $data])
            ->all();
    }

    /**
     * Look up matching UIDs using the configured search or server-side sort.
     */
    protected function matchingUids(): Collection
    {
        return match (true) {
            $this->ordering instanceof UidOrder => $this->search(),
            $this->ordering instanceof ImapSort => $this->sort($this->ordering),
        };
    }

    /**
     * Execute an IMAP search request.
     */
    protected function search(): Collection
    {
        // If the query is empty, default to fetching all.
        if ($this->query->isEmpty()) {
            $this->query->all();
        }

        $compiled = $this->query->compile();
        $charset = $compiled->charset;

        if ($charset !== null) {
            $capabilities = $this->folder->mailbox()->capabilities();

            // Dual-version servers remain in rev1 mode until rev2 is enabled.
            // https://www.rfc-editor.org/rfc/rfc9051#appendix-A
            $rev2 = $capabilities->enabled('IMAP4REV2')
                || ($capabilities->has('IMAP4REV2') && ! $capabilities->has('IMAP4REV1'));

            // UTF-8 sessions prohibit an explicit SEARCH charset.
            // https://www.rfc-editor.org/rfc/rfc6855#section-3
            if ($capabilities->enabled('UTF8=ACCEPT') || $rev2) {
                $charset = null;
            }
        }

        $response = $this->connection()->search([$compiled->criteria()], charset: $charset);

        return new Collection(array_map(
            fn (Token $token) => $token->value,
            $response->tokensAfter(2)
        ));
    }

    /**
     * Execute an IMAP UID SORT request using RFC 5256.
     */
    protected function sort(ImapSort $sort): Collection
    {
        if (! $this->folder->mailbox()->capabilities()->supports('SORT')) {
            throw new ImapCapabilityException(
                'Unable to sort messages. IMAP server does not support SORT capability.'
            );
        }

        if ($this->query->isEmpty()) {
            $this->query->all();
        }

        $response = $this->connection()->sort($sort, $this->query->toTokens());

        return new Collection(array_map(
            fn (Token $token) => $token->value,
            $response->tokensAfter(2)
        ));
    }

    /**
     * Get the UID for the given identifier.
     */
    protected function id(int $id, ImapIdentifier $identifier = ImapIdentifier::Uid): ?FetchedMessageData
    {
        try {
            return $this->connection()->fetch($id, 'UID', identifier: $identifier)->messages()[0] ?? null;
        } catch (ImapCommandException $e) {
            // IMAP servers may return an error if the message number is not found.
            // If the identifier being used is a message number, and the message
            // number is in the command tokens, we can assume this has occurred
            // and safely ignore the error and return null.
            if (
                $identifier === ImapIdentifier::MessageNumber
                && in_array($id, $e->command()->tokens())
            ) {
                return null;
            }

            // Otherwise, re-throw the exception.
            throw $e;
        }
    }

    /**
     * Get the connection instance.
     */
    protected function connection(): ConnectionInterface
    {
        return $this->folder->mailbox()->connection();
    }
}
