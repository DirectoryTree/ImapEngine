<?php

namespace DirectoryTree\ImapEngine\Connection\Wheres;

use DirectoryTree\ImapEngine\Connection\RawQueryKey;
use DirectoryTree\ImapEngine\Connection\RawQueryValue;
use DirectoryTree\ImapEngine\Enums\ImapSearchKey;

class BasicWhere implements WhereClauseInterface
{
    /**
     * Create a search clause for a single key.
     */
    public function __construct(
        public readonly ImapSearchKey|RawQueryKey $key,
        public readonly RawQueryValue|string|null $value,
        protected readonly string $boolean,
        public readonly bool $not = false,
        public readonly ?string $header = null,
    ) {}

    /**
     * {@inheritDoc}
     */
    public function isOr(): bool
    {
        return $this->boolean === 'OR';
    }
}
