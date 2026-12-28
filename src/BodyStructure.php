<?php

namespace DirectoryTree\ImapEngine;

use Countable;
use DirectoryTree\Imap\Connection\Responses\Data\ListData;
use Generator;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Support\Arr;
use IteratorAggregate;
use JsonSerializable;
use Traversable;

/**
 * @implements IteratorAggregate<int, BodyStructurePart>
 */
class BodyStructure implements Arrayable, Countable, IteratorAggregate, JsonSerializable
{
    /**
     * Constructor.
     */
    public function __construct(
        protected BodyStructurePart $root,
    ) {}

    /**
     * Parse the message's BODYSTRUCTURE response.
     */
    public static function fromListData(?ListData $data): ?static
    {
        return $data?->first() ? new static(BodyStructurePart::fromListData($data)) : null;
    }

    /**
     * Get the root MIME part.
     */
    public function root(): BodyStructurePart
    {
        return $this->root;
    }

    /**
     * Determine if the message is multipart.
     */
    public function isMultipart(): bool
    {
        return $this->root->isMultipart();
    }

    /**
     * Get the MIME subtype.
     */
    public function subtype(): string
    {
        return $this->root->subtype();
    }

    /**
     * Get the content type.
     */
    public function contentType(): string
    {
        return $this->root->contentType();
    }

    /**
     * Get the content type parameters.
     */
    public function parameters(): array
    {
        return $this->root->parameters();
    }

    /**
     * Get the multipart boundary.
     */
    public function boundary(): ?string
    {
        return $this->root->boundary();
    }

    /**
     * Get the top-level numbered parts. A single-part message is itself part 1.
     *
     * @return BodyStructurePart[]
     */
    public function parts(): array
    {
        return $this->isMultipart() ? $this->root->parts() : [$this->root];
    }

    /**
     * Get the individual body parts in message order, excluding multipart containers.
     *
     * @return BodyStructurePart[]
     */
    public function flatten(): array
    {
        $parts = [];

        foreach ($this->walk() as $part) {
            if (! $part->isMultipart()) {
                $parts[] = $part;
            }
        }

        return $parts;
    }

    /**
     * Find a part by its IMAP part number.
     */
    public function find(string $partNumber): ?BodyStructurePart
    {
        return Arr::first($this->walk(), fn (BodyStructurePart $part): bool => $part->partNumber() === $partNumber);
    }

    /**
     * Get the text/plain part if available.
     */
    public function text(): ?BodyStructurePart
    {
        return Arr::first($this->walk(), fn (BodyStructurePart $part): bool => $part->isText());
    }

    /**
     * Get the text/html part if available.
     */
    public function html(): ?BodyStructurePart
    {
        return Arr::first($this->walk(), fn (BodyStructurePart $part): bool => $part->isHtml());
    }

    /**
     * Get all attachment parts.
     *
     * @return BodyStructurePart[]
     */
    public function attachments(): array
    {
        $attachments = [];

        foreach ($this->walk() as $part) {
            if ($part->isAttachment()) {
                $attachments[] = $part;
            }
        }

        return $attachments;
    }

    /**
     * Determine if the message has attachments.
     */
    public function hasAttachments(): bool
    {
        return $this->attachmentCount() > 0;
    }

    /**
     * Get the count of attachments.
     */
    public function attachmentCount(): int
    {
        return count($this->attachments());
    }

    /**
     * Get the count of top-level parts.
     */
    public function count(): int
    {
        return count($this->parts());
    }

    /**
     * Get an iterator for the top-level parts.
     */
    public function getIterator(): Traversable
    {
        yield from $this->parts();
    }

    /**
     * Get the array representation.
     */
    public function toArray(): array
    {
        return $this->root->toArray();
    }

    /**
     * Get the JSON representation.
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    /**
     * Visit each numbered part before its children.
     *
     * @param  BodyStructurePart[]|null  $parts
     * @return Generator<string, BodyStructurePart>
     */
    protected function walk(?array $parts = null): Generator
    {
        foreach ($parts ?? $this->parts() as $part) {
            yield $part->partNumber() => $part;

            if ($part->isMultipart()) {
                yield from $this->walk($part->parts());
            }
        }
    }
}
