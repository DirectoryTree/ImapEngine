<?php

namespace DirectoryTree\ImapEngine\Selection;

use DirectoryTree\ImapEngine\Collections\ResponseCollection;
use DirectoryTree\ImapEngine\Connection\Responses\Data\ListData;
use DirectoryTree\ImapEngine\Connection\Responses\Response;
use DirectoryTree\ImapEngine\Connection\Responses\UntaggedResponse;
use DirectoryTree\ImapEngine\FetchResult;

class Result
{
    /**
     * Constructor.
     */
    public function __construct(
        protected ?int $exists = null,
        protected ?int $recent = null,
        protected ?int $uidValidity = null,
        protected ?int $uidNext = null,
        protected ?int $highestModSequence = null,
        protected array $permanentFlags = [],
        protected FetchResult $changes = new FetchResult,
        protected ResponseCollection $responses = new ResponseCollection,
    ) {}

    /**
     * Create a selection result from IMAP responses.
     */
    public static function fromResponses(ResponseCollection $responses): static
    {
        $current = static::forSelectedFolder($responses);

        $exists = null;
        $recent = null;
        $uidValidity = null;
        $uidNext = null;
        $highestModSequence = null;
        $permanentFlags = [];

        foreach ($current->untagged() as $response) {
            match ($response->name()) {
                'EXISTS' => $exists = $response->number(),
                'RECENT' => $recent = $response->number(),
                default => null,
            };

            if (! $code = $response->code()) {
                continue;
            }

            $value = $code->tokenAt(1);

            match ($code->name()) {
                'NOMODSEQ' => $highestModSequence = null,
                'UIDNEXT' => $uidNext = (int) $value->value,
                'UIDVALIDITY' => $uidValidity = (int) $value->value,
                'HIGHESTMODSEQ' => $highestModSequence = (int) $value->value,
                'PERMANENTFLAGS' => $permanentFlags = $value instanceof ListData ? $value->values() : [],
                default => null,
            };
        }

        return new static(
            exists: $exists,
            recent: $recent,
            uidValidity: $uidValidity,
            uidNext: $uidNext,
            highestModSequence: $highestModSequence,
            permanentFlags: $permanentFlags,
            changes: FetchResult::fromResponses($current),
            responses: $responses,
        );
    }

    /**
     * Exclude updates for the previous folder when switching folders.
     *
     * @see https://www.rfc-editor.org/rfc/rfc7162#section-3.2.11
     */
    protected static function forSelectedFolder(ResponseCollection $responses): ResponseCollection
    {
        $closed = $responses->values()->search(
            fn (Response $response) => $response instanceof UntaggedResponse
                && $response->isOk()
                && $response->code()?->name() === 'CLOSED'
        );

        return $closed === false ? $responses : $responses->slice($closed + 1)->values();
    }

    /**
     * Get the number of messages in the folder.
     */
    public function exists(): ?int
    {
        return $this->exists;
    }

    /**
     * Get the number of messages with the recent flag.
     */
    public function recent(): ?int
    {
        return $this->recent;
    }

    /**
     * Get the folder UID validity value.
     */
    public function uidValidity(): ?int
    {
        return $this->uidValidity;
    }

    /**
     * Get the predicted next message UID.
     */
    public function uidNext(): ?int
    {
        return $this->uidNext;
    }

    /**
     * Get the highest modification sequence in the folder.
     */
    public function highestModSequence(): ?int
    {
        return $this->highestModSequence;
    }

    /**
     * Get the flags that can be permanently changed.
     */
    public function permanentFlags(): array
    {
        return $this->permanentFlags;
    }

    /**
     * Determine if the folder supports persistent modification sequences.
     */
    public function supportsModSequences(): bool
    {
        return ! is_null($this->highestModSequence);
    }

    /**
     * Get the changes and responses for the selected folder only.
     */
    public function changes(): FetchResult
    {
        return $this->changes;
    }

    /**
     * Get all raw IMAP responses, including updates for the previous folder.
     */
    public function responses(): ResponseCollection
    {
        return $this->responses;
    }
}
