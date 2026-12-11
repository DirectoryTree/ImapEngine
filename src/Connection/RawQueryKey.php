<?php

namespace DirectoryTree\ImapEngine\Connection;

/**
 * A trusted raw IMAP search key or expression.
 *
 * Raw keys bypass structured search-key validation and must not contain
 * untrusted input.
 */
class RawQueryKey
{
    /**
     * Constructor.
     */
    public function __construct(
        public readonly string $value
    ) {}
}
