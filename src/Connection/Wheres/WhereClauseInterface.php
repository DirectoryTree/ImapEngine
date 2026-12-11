<?php

namespace DirectoryTree\ImapEngine\Connection\Wheres;

interface WhereClauseInterface
{
    /**
     * Determine if the clause is joined to the preceding criteria with OR.
     */
    public function isOr(): bool;
}
