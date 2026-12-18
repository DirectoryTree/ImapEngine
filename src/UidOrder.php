<?php

namespace DirectoryTree\ImapEngine;

use DirectoryTree\Imap\Enums\SortDirection;

class UidOrder
{
    /**
     * Constructor.
     */
    public function __construct(
        public SortDirection $direction,
    ) {}
}
