<?php

namespace DirectoryTree\ImapEngine\Testing;

use BackedEnum;
use DirectoryTree\Imap\Connection\Responses\Data\ListData;
use DirectoryTree\Imap\FetchedMessageData;
use DirectoryTree\Imap\FetchItemInterface;
use DirectoryTree\ImapEngine\BodyStructure;
use DirectoryTree\ImapEngine\HasFlags;
use DirectoryTree\ImapEngine\HasMessageAccessors;
use DirectoryTree\ImapEngine\HasParsedMessage;
use DirectoryTree\ImapEngine\MessageData\Attribute;
use DirectoryTree\ImapEngine\MessageInterface;
use DirectoryTree\ImapEngine\Support\Enum;

class FakeMessage implements MessageInterface
{
    use HasFlags, HasMessageAccessors, HasParsedMessage;

    /**
     * Additional attributes keyed by their FETCH response name.
     *
     * @var array<string, mixed>
     */
    protected array $attributes = [];

    /**
     * Constructor.
     */
    public function __construct(
        protected int $uid,
        protected array $flags = [],
        protected string $contents = '',
        protected ?int $size = null,
        protected ?ListData $bodyStructure = null,
        protected ?int $modSequence = null,
    ) {}

    /**
     * Set the value returned for a fetch item.
     */
    public function with(FetchItemInterface $item, mixed $value): static
    {
        match ($item) {
            Attribute::Flags => $this->flags = $value,
            Attribute::Size => $this->size = $value,
            Attribute::ModSequence => $this->modSequence = $value,
            Attribute::BodyStructure => $this->bodyStructure = $value,
            default => $this->attributes[$item->key()] = $value,
        };

        return $this;
    }

    /**
     * {@inheritDoc}
     */
    public function data(): FetchedMessageData
    {
        $attributes = [
            ...$this->attributes,
            'UID' => $this->uid(),
            'FLAGS' => $this->flags(),
            'RFC822.SIZE' => $this->size(),
        ];

        if (! is_null($this->modSequence)) {
            $attributes['MODSEQ'] = [$this->modSequence()];
        }

        if ($this->bodyStructure) {
            $attributes['BODYSTRUCTURE'] = $this->bodyStructure;
        }

        return new FetchedMessageData($attributes);
    }

    /**
     * {@inheritDoc}
     */
    public function uid(): int
    {
        return $this->uid;
    }

    /**
     * {@inheritDoc}
     */
    public function size(): int
    {
        return $this->size ?? strlen($this->contents);
    }

    /**
     * {@inheritDoc}
     */
    public function modSequence(): ?int
    {
        return $this->modSequence;
    }

    /**
     * {@inheritDoc}
     */
    public function is(MessageInterface $message): bool
    {
        return $message instanceof self
            && $this->uid === $message->uid
            && $this->flags === $message->flags
            && $this->contents === $message->contents;
    }

    /**
     * {@inheritDoc}
     */
    public function flag(BackedEnum|string $flag, string $operation, bool $expunge = false): void
    {
        $flag = Enum::value($flag);

        if ($operation === '+') {
            $this->flags = array_unique([...$this->flags, $flag]);
        } else {
            $this->flags = array_filter($this->flags, fn (string $value) => $value !== $flag);
        }
    }

    /**
     * {@inheritDoc}
     */
    public function flags(): array
    {
        return $this->flags;
    }

    /**
     * {@inheritDoc}
     */
    public function bodyStructure(): ?BodyStructure
    {
        return BodyStructure::fromListData($this->bodyStructure);
    }

    /**
     * {@inheritDoc}
     */
    public function hasBodyStructure(): bool
    {
        return (bool) $this->bodyStructure?->first();
    }

    /**
     * {@inheritDoc}
     */
    public function bodyPart(string $partNumber, bool $peek = true, int $offset = 0, ?int $length = null): ?string
    {
        return null;
    }

    /**
     * {@inheritDoc}
     */
    public function isEmpty(): bool
    {
        return empty($this->contents);
    }

    /**
     * {@inheritDoc}
     */
    public function __toString(): string
    {
        return $this->contents;
    }
}
