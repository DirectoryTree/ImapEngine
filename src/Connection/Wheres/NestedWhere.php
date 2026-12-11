<?php

namespace DirectoryTree\ImapEngine\Connection\Wheres;

use DirectoryTree\ImapEngine\Connection\ImapQueryBuilder;

class NestedWhere implements WhereClauseInterface
{
    /**
     * Create a search clause from a nested query.
     */
    public function __construct(
        public readonly ImapQueryBuilder $query,
        protected readonly string $boolean,
    ) {}

    /**
     * {@inheritDoc}
     */
    public function isOr(): bool
    {
        return $this->boolean === 'OR';
    }
}
