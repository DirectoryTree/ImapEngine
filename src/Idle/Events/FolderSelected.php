<?php

namespace DirectoryTree\ImapEngine\Idle\Events;

use DirectoryTree\Imap\SelectionResult;

class FolderSelected implements EventInterface
{
    /**
     * Constructor.
     */
    public function __construct(
        protected string $folder,
        protected SelectionResult $selection,
    ) {}

    /**
     * Get the folder path.
     */
    public function folder(): string
    {
        return $this->folder;
    }

    /**
     * Get the event type.
     */
    public function type(): string
    {
        return 'SELECT';
    }

    /**
     * Get the result of selecting the folder.
     */
    public function selection(): SelectionResult
    {
        return $this->selection;
    }
}
