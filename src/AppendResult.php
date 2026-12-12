<?php

namespace DirectoryTree\ImapEngine;

use DirectoryTree\ImapEngine\Connection\Responses\TaggedResponse;

/**
 * @see https://datatracker.ietf.org/doc/html/rfc4315#section-3
 */
class AppendResult
{
    /**
     * Constructor.
     */
    public function __construct(
        protected ?int $uidValidity = null,
        protected ?int $uid = null,
    ) {}

    /**
     * Create an append result from the tagged response.
     */
    public static function fromResponse(TaggedResponse $response): static
    {
        $code = $response->code();

        if ($code?->name() !== 'APPENDUID') {
            return new static;
        }

        return new static(
            uidValidity: (int) $code->tokenAt(1)->value,
            uid: (int) $code->tokenAt(2)->value,
        );
    }

    /**
     * Get the mailbox UID validity value.
     */
    public function uidValidity(): ?int
    {
        return $this->uidValidity;
    }

    /**
     * Get the appended message UID.
     */
    public function uid(): ?int
    {
        return $this->uid;
    }
}
