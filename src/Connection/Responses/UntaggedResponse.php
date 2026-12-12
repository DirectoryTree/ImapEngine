<?php

namespace DirectoryTree\ImapEngine\Connection\Responses;

use DirectoryTree\ImapEngine\Connection\Tokens\Atom;
use DirectoryTree\ImapEngine\Connection\Tokens\Number;

class UntaggedResponse extends Response
{
    /**
     * Get the raw token following the asterisk.
     */
    public function type(): Atom|Number
    {
        return $this->tokens[1];
    }

    /**
     * Get the uppercase response name, skipping the optional number.
     */
    public function name(): string
    {
        $type = $this->type();

        return strtoupper($type instanceof Number ? $this->tokenAt(2)->value : $type->value);
    }

    /**
     * Get the message count or sequence number, if present.
     */
    public function number(): ?int
    {
        $type = $this->type();

        return $type instanceof Number ? (int) $type->value : null;
    }

    /**
     * Determine if the response has an OK status.
     */
    public function isOk(): bool
    {
        return $this->name() === 'OK';
    }
}
