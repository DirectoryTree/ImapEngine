<?php

namespace DirectoryTree\ImapEngine\Connection\Wheres;

use DirectoryTree\ImapEngine\Connection\RawQueryValue;

class BasicWhere implements WhereClauseInterface
{
    /**
     * Create a search clause for a single key.
     */
    public function __construct(
        public readonly string $key,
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
