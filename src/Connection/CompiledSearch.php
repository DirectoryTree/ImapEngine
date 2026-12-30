<?php

namespace DirectoryTree\ImapEngine\Connection;

use DirectoryTree\Imap\Connection\ImapCommandArgument;
use InvalidArgumentException;

class CompiledSearch
{
    /**
     * Create the compiled search criteria.
     *
     * @param  list<string|array{string, string}>  $parts
     */
    public function __construct(
        public readonly array $parts,
        public readonly ?string $charset = null,
    ) {}

    /**
     * Get the criteria shared by SEARCH and SORT, without a charset clause.
     *
     * @return list<ImapCommandArgument>
     */
    public function criteria(): array
    {
        if (! $this->parts) {
            throw new InvalidArgumentException('At least one search criterion is required.');
        }

        return [new ImapCommandArgument($this->parts)];
    }
}
