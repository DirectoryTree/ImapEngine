<?php

namespace DirectoryTree\ImapEngine;

trait ComparesFolders
{
    /**
     * Determine if two folders are the same.
     */
    protected function isSameFolder(FolderInterface $a, FolderInterface $b): bool
    {
        $samePath = $a->path() === $b->path()
            || (strtoupper($a->path()) === 'INBOX' && strtoupper($b->path()) === 'INBOX');

        return $samePath && $a->mailbox()->fingerprint() === $b->mailbox()->fingerprint();
    }
}
