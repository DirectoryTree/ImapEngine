<?php

namespace DirectoryTree\ImapEngine\Connection\Responses;

use DirectoryTree\ImapEngine\Connection\Tokens\Atom;
use DirectoryTree\ImapEngine\Connection\Tokens\Number;

class TaggedResponse extends Response
{
    /**
     * Get the response tag.
     */
    public function tag(): Atom|Number
    {
        return $this->tokens[0];
    }

    /**
     * Get the response status token.
     */
    public function status(): Atom
    {
        return $this->tokens[1];
    }

    /**
     * Determine if the response was successful.
     */
    public function successful(): bool
    {
        return strtoupper($this->status()->value) === 'OK';
    }

    /**
     * Determine if the response failed.
     */
    public function failed(): bool
    {
        return in_array(strtoupper($this->status()->value), ['NO', 'BAD']);
    }
}
