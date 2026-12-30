<?php

namespace DirectoryTree\ImapEngine;

use DirectoryTree\Imap\Enums\ImapSortDirection;

class UidOrder
{
    /**
     * Constructor.
     */
    public function __construct(
        public ImapSortDirection $direction,
    ) {}
}
