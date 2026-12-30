<?php

namespace DirectoryTree\ImapEngine\Testing;

use BackedEnum;
use Carbon\Carbon;
use DateTimeInterface;
use DirectoryTree\Imap\AppendResult;
use DirectoryTree\Imap\Collections\MessageCollection as ImapMessageCollection;
use DirectoryTree\Imap\Collections\VanishedCollection;
use DirectoryTree\Imap\Enums\ImapIdentifier;
use DirectoryTree\Imap\Enums\ImapSortDirection;
use DirectoryTree\Imap\Enums\ImapSortKey;
use DirectoryTree\Imap\FetchedMessageData;
use DirectoryTree\Imap\FetchResult;
use DirectoryTree\Imap\Support\SequenceSet;
use DirectoryTree\Imap\Vanished;
use DirectoryTree\ImapEngine\Collections\MessageCollection;
use DirectoryTree\ImapEngine\Connection\ImapQueryBuilder;
use DirectoryTree\ImapEngine\MessageData;
use DirectoryTree\ImapEngine\MessageInterface;
use DirectoryTree\ImapEngine\MessageQueryInterface;
use DirectoryTree\ImapEngine\Pagination\Cursor;
use DirectoryTree\ImapEngine\Pagination\CursorPaginator;
use DirectoryTree\ImapEngine\Pagination\LengthAwarePaginator;
use DirectoryTree\ImapEngine\QueriesMessages;
use DirectoryTree\ImapEngine\UidOrder;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\ItemNotFoundException;
use Illuminate\Support\LazyCollection;
use InvalidArgumentException;

class FakeMessageQuery implements MessageQueryInterface
{
    use QueriesMessages;

    /**
     * Constructor.
     */
    public function __construct(
        protected FakeFolder $folder,
        protected ImapQueryBuilder $query = new ImapQueryBuilder
    ) {
        $this->ordering = new UidOrder(ImapSortDirection::Descending);
    }

    /**
     * {@inheritDoc}
     */
    public function get(): MessageCollection
    {
        return $this->applyOrdering($this->messages());
    }

    /**
     * Select the folder and retrieve its messages.
     */
    protected function messages(): MessageCollection
    {
        $this->folder->select();

        return $this->folder->getMessages();
    }

    /**
     * {@inheritDoc}
     */
    public function uids(): Collection
    {
        return $this->get()->toBase()
            ->forPage($this->page, $this->limit)
            ->values()
            ->map(fn (MessageInterface $message) => $message->uid());
    }

    /**
     * {@inheritDoc}
     */
    public function changesSince(int $modSequence, array|int $uids, bool $vanished = false): FetchResult
    {
        $uids = (array) $uids;

        if ($uids === []) {
            return new FetchResult;
        }

        if ($modSequence < 0) {
            throw new InvalidArgumentException('Invalid IMAP modification sequence.');
        }

        $this->assertCanFetchChanges($vanished);

        $items = $this->items ?: [MessageData::flags()];

        $messages = $this->messages()->toBase()
            ->filter(fn (FakeMessage $message) => in_array($message->uid(), $uids, true))
            ->filter(fn (FakeMessage $message) => ($message->modSequence() ?? 0) > $modSequence)
            ->map(fn (FakeMessage $message): FetchedMessageData => $message->data()->only('UID', 'MODSEQ', ...$items))
            ->values();

        $vanishedUids = $vanished
            ? $this->folder->vanishedSince($modSequence, $uids)
            : [];

        return new FetchResult(
            new ImapMessageCollection($messages->all()),
            new VanishedCollection($vanishedUids
                ? [new Vanished(SequenceSet::format($vanishedUids), earlier: true)]
                : []),
        );
    }

    /**
     * {@inheritDoc}
     */
    public function count(): int
    {
        return $this->messages()->count();
    }

    /**
     * {@inheritDoc}
     */
    public function first(): ?MessageInterface
    {
        return $this->get()->first();
    }

    /**
     * {@inheritDoc}
     */
    public function firstOrFail(): MessageInterface
    {
        return $this->get()->firstOrFail();
    }

    /**
     * {@inheritDoc}
     */
    public function append(string $message, mixed $flags = null, ?DateTimeInterface $date = null): AppendResult
    {
        $uid = $this->folder->nextUid();

        $this->folder->addMessage(
            FakeMessage::fromRaw($uid, $message)
                ->withFlags(Arr::wrap($flags))
                ->withInternalDate($date ?? Carbon::now())
        );

        return new AppendResult(uid: $uid);
    }

    /**
     * Apply the selected ordering strategy.
     */
    protected function applyOrdering(MessageCollection $messages): MessageCollection
    {
        $byUid = fn (MessageInterface $message): int => $message->uid();

        if ($this->ordering instanceof UidOrder) {
            return $messages->sortBy($byUid, descending: $this->ordering->direction === ImapSortDirection::Descending)->values();
        }

        // IMAP uses mailbox order to break ties after all explicit sort criteria.
        $messages = $messages->sortBy($byUid);

        foreach (array_reverse($this->ordering->criteria) as $criterion) {
            $messages = $messages->sortBy(
                fn (MessageInterface $message): mixed => $this->sortValue($message, $criterion->key),
                descending: $criterion->direction === ImapSortDirection::Descending,
            );
        }

        return $messages->values();
    }

    /**
     * Get a message's value for the given sort key.
     */
    protected function sortValue(MessageInterface $message, ImapSortKey $key): mixed
    {
        return match ($key) {
            ImapSortKey::Cc => Arr::first($message->cc())?->email() ?? '',
            ImapSortKey::To => Arr::first($message->to())?->email() ?? '',
            ImapSortKey::Date => $message->date()?->getTimestamp() ?? 0,
            ImapSortKey::From => $message->from()?->email() ?? '',
            ImapSortKey::Size => $message->size(),
            ImapSortKey::Arrival => $this->arrivalTime($message),
            ImapSortKey::Subject => $message->subject() ?? '',
        };
    }

    /**
     * Sort undated fixtures before messages with a known arrival time.
     */
    protected function arrivalTime(MessageInterface $message): int
    {
        $date = $message->data()->get(MessageData::internalDate());

        return is_null($date) ? PHP_INT_MIN : Carbon::parse($date)->getTimestamp();
    }

    /**
     * {@inheritDoc}
     */
    public function chunk(callable $callback, int $chunkSize = 10, int $startChunk = 1): void
    {
        $messages = $this->get();
        $total = $messages->count();

        foreach ($this->chunks($messages, $chunkSize, $startChunk) as $page => $chunk) {
            $chunk = $chunk->values();
            $chunk->total($total);

            if ($callback($chunk, $page) === false) {
                break;
            }
        }
    }

    /**
     * {@inheritDoc}
     */
    public function lazy(int $chunkSize = 10): LazyCollection
    {
        return new LazyCollection(function () {
            yield from $this->get();
        });
    }

    /**
     * {@inheritDoc}
     */
    public function paginate(int $perPage = 5, $page = null, string $pageName = 'page'): LengthAwarePaginator
    {
        return $this->get()->paginate($perPage, $page, $pageName);
    }

    /**
     * {@inheritDoc}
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
        $uidValidity = (int) ($this->folder->status()['UIDVALIDITY'] ?? 1);

        $cursor?->assertMatches($mailbox, $folder, $uidValidity, $this->ordering->direction->value);

        $messages = $this->get();
        $maxUid = $cursor?->maxUid ?? (int) $messages->max(fn (MessageInterface $message) => $message->uid());
        $boundary = $cursor?->uid ?? ($this->ordering->direction === ImapSortDirection::Ascending ? 0 : $maxUid + 1);

        $messages = $messages->filter(fn (MessageInterface $message) => $message->uid() <= $maxUid && (
            $this->ordering->direction === ImapSortDirection::Ascending ? $message->uid() > $boundary : $message->uid() < $boundary
        ))->values();

        $selected = $messages->take($perPage);

        $next = $messages->count() > $perPage ? new Cursor(
            mailbox: $mailbox,
            folder: $folder,
            uid: $selected->last()->uid(),
            maxUid: $maxUid,
            uidValidity: $uidValidity,
            direction: $this->ordering->direction->value,
        ) : null;

        return new CursorPaginator($selected, $next);
    }

    /**
     * {@inheritDoc}
     */
    public function findOrFail(int $id, ImapIdentifier $identifier = ImapIdentifier::Uid): MessageInterface
    {
        return $this->find($id, $identifier) ?? throw new ItemNotFoundException;
    }

    /**
     * {@inheritDoc}
     */
    public function find(int $id, ImapIdentifier $identifier = ImapIdentifier::Uid): ?MessageInterface
    {
        if ($identifier === ImapIdentifier::Uid) {
            return $this->get()->find($id);
        }

        $this->folder->select();

        return $this->folder->getMessageBySequenceNumber($id);
    }

    /**
     * {@inheritDoc}
     */
    public function destroy(array|int $uids, bool $expunge = false): void
    {
        $messages = $this->get()->keyBy(
            fn (MessageInterface $message) => $message->uid()
        );

        foreach ((array) $uids as $uid) {
            $messages->pull($uid);
        }

        $this->folder->setMessages(
            $messages->values()
        );
    }

    /**
     * {@inheritDoc}
     */
    public function flag(BackedEnum|string $flag, string $operation, bool $expunge = false): int
    {
        return $this->count();
    }

    /**
     * {@inheritDoc}
     */
    public function markRead(): int
    {
        return $this->count();
    }

    /**
     * {@inheritDoc}
     */
    public function markUnread(): int
    {
        return $this->count();
    }

    /**
     * {@inheritDoc}
     */
    public function markFlagged(): int
    {
        return $this->count();
    }

    /**
     * {@inheritDoc}
     */
    public function unmarkFlagged(): int
    {
        return $this->count();
    }

    /**
     * {@inheritDoc}
     */
    public function delete(bool $expunge = false): int
    {
        $count = $this->count();

        $this->folder->setMessages(new MessageCollection);

        return $count;
    }

    /**
     * {@inheritDoc}
     */
    public function move(string $folder, bool $expunge = false): int
    {
        return $this->count();
    }

    /**
     * {@inheritDoc}
     */
    public function copy(string $folder): int
    {
        return $this->count();
    }
}
