<?php

namespace DirectoryTree\ImapEngine\Connection;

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
     * Get the arguments for a SEARCH command.
     *
     * @return list<string|ImapCommandArgument>
     */
    public function toSearchTokens(): array
    {
        $criteria = new ImapCommandArgument($this->parts);

        return $this->charset ? ["CHARSET {$this->charset}", $criteria] : [$criteria];
    }

    /**
     * Get the criteria for a SORT command, which supplies its own charset.
     *
     * @return list<ImapCommandArgument>
     */
    public function toSortTokens(): array
    {
        return [new ImapCommandArgument($this->parts)];
    }
}
