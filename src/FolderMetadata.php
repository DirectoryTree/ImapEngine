<?php

namespace DirectoryTree\ImapEngine;

readonly class FolderMetadata
{
    /**
     * Constructor.
     *
     * @param  string[]  $attributes
     */
    public function __construct(
        public array $attributes,
        public string $delimiter,
    ) {}

    /**
     * Get the metadata from the given folder.
     */
    public static function from(FolderInterface $folder): static
    {
        return new static($folder->attributes(), $folder->delimiter());
    }
}
