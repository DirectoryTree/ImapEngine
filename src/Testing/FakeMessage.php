<?php

namespace DirectoryTree\ImapEngine\Testing;

use BackedEnum;
use DateTimeInterface;
use DirectoryTree\Imap\Connection\Responses\Data\ListData;
use DirectoryTree\Imap\FetchedMessageData;
use DirectoryTree\Imap\FetchItemInterface;
use DirectoryTree\ImapEngine\BodyStructure;
use DirectoryTree\ImapEngine\HasFlags;
use DirectoryTree\ImapEngine\HasMessageAccessors;
use DirectoryTree\ImapEngine\HasParsedMessage;
use DirectoryTree\ImapEngine\MessageData;
use DirectoryTree\ImapEngine\MessageData\Attribute;
use DirectoryTree\ImapEngine\MessageInterface;
use DirectoryTree\ImapEngine\Support\Enum;
use DirectoryTree\ImapEngine\Support\MimeMessage;
use InvalidArgumentException;

class FakeMessage implements MessageInterface
{
    use HasFlags, HasMessageAccessors, HasParsedMessage;

    /**
     * The message's fetched attributes.
     */
    protected FetchedMessageData $data;

    /**
     * Constructor.
     */
    public function __construct(int $uid)
    {
        $this->data = new FetchedMessageData([
            'UID' => $uid,
            'FLAGS' => [],
            'RFC822.SIZE' => 0,
        ]);
    }

    /**
     * Leave the parsed message and its streams out of the serialized fake.
     */
    public function __sleep(): array
    {
        return ['data'];
    }

    /**
     * Make a fake message with the given UID.
     */
    public static function make(int $uid): static
    {
        return new static($uid);
    }

    /**
     * Make a fake message from raw MIME contents.
     */
    public static function fromRaw(int $uid, string $contents): static
    {
        $message = static::make($uid);

        if ($contents === '') {
            return $message;
        }

        // BODY[HEADER] includes the blank line separating the headers from the body.
        $parts = preg_split('/^(\r?\n)/m', $contents, 2, PREG_SPLIT_DELIM_CAPTURE);

        if (count($parts) === 1) {
            return $message->withHeaders($contents);
        }

        [$headers, $separator, $body] = $parts;

        return $message->withHeaders($headers.$separator)->withBody($body);
    }

    /**
     * Set the raw message headers.
     */
    public function withHeaders(?string $headers): static
    {
        return $this->with(MessageData::headers(), $headers);
    }

    /**
     * Set the raw message body.
     */
    public function withBody(?string $body): static
    {
        return $this->with(MessageData::text(), $body);
    }

    /**
     * Replace the message flags.
     *
     * @param  array<BackedEnum|string>  $flags
     */
    public function withFlags(array $flags): static
    {
        return $this->with(Attribute::Flags, $flags);
    }

    /**
     * Override the size in bytes until the contents change or the override is cleared.
     */
    public function withSize(?int $size): static
    {
        return $this->with(Attribute::Size, $size);
    }

    /**
     * Set the date and time the message arrived in the mailbox.
     */
    public function withInternalDate(DateTimeInterface $date): static
    {
        return $this->with(Attribute::InternalDate, $date->format('d-M-Y H:i:s O'));
    }

    /**
     * Set the message modification sequence.
     */
    public function withModSequence(?int $modSequence): static
    {
        return $this->with(Attribute::ModSequence, $modSequence);
    }

    /**
     * Set the message's BODYSTRUCTURE response.
     */
    public function withBodyStructure(?ListData $structure): static
    {
        return $this->with(Attribute::BodyStructure, $structure);
    }

    /**
     * Set the contents of a MIME body part.
     */
    public function withBodyPart(string $partNumber, ?string $contents): static
    {
        return $this->with(MessageData::section($partNumber), $contents);
    }

    /**
     * Set the value returned for a fetch item.
     */
    public function with(FetchItemInterface $item, mixed $value): static
    {
        if ($item === Attribute::Flags) {
            $value = Enum::values($value);
        }

        $this->mergeData([$item->key() => $value]);

        return $this;
    }

    /**
     * {@inheritDoc}
     */
    public function data(): FetchedMessageData
    {
        return $this->data;
    }

    /**
     * {@inheritDoc}
     */
    public function uid(): int
    {
        return $this->data->uid();
    }

    /**
     * {@inheritDoc}
     */
    public function size(): int
    {
        return $this->data->size();
    }

    /**
     * {@inheritDoc}
     */
    public function modSequence(): ?int
    {
        return $this->data->modSequence();
    }

    /**
     * {@inheritDoc}
     */
    public function is(MessageInterface $message): bool
    {
        return $message instanceof self
            && $this->uid() === $message->uid()
            && $this->flags() === $message->flags()
            && (string) $this === (string) $message;
    }

    /**
     * {@inheritDoc}
     */
    public function flag(BackedEnum|string $flag, string $operation, bool $expunge = false): void
    {
        $flag = Enum::value($flag);

        $this->withFlags(match ($operation) {
            '+' => array_unique([...$this->flags(), $flag]),
            '-' => array_diff($this->flags(), [$flag]),
        });
    }

    /**
     * {@inheritDoc}
     */
    public function flags(): array
    {
        return $this->data->flags();
    }

    /**
     * {@inheritDoc}
     */
    public function bodyStructure(): ?BodyStructure
    {
        return BodyStructure::fromListData($this->data->bodyStructure());
    }

    /**
     * {@inheritDoc}
     */
    public function hasBodyStructure(): bool
    {
        return (bool) $this->data->bodyStructure()?->first();
    }

    /**
     * {@inheritDoc}
     */
    public function bodyPart(string $partNumber, bool $peek = true, int $offset = 0, ?int $length = null): ?string
    {
        $item = MessageData::section($partNumber);

        if (is_null($length) && $offset !== 0) {
            throw new InvalidArgumentException('A partial fetch requires a length.');
        }

        $partial = is_null($length) ? null : $item->partial($offset, $length);

        if ($partial && $this->data->has($partial)) {
            $item = $partial;
            $offset = 0;
        }

        if (is_null($part = $this->data->get($item))) {
            return null;
        }

        if (! $peek) {
            $this->markRead();
        }

        return substr($part, $offset, $length);
    }

    /**
     * {@inheritDoc}
     */
    public function isEmpty(): bool
    {
        return $this->data->head() === '' && $this->data->body() === '';
    }

    /**
     * {@inheritDoc}
     */
    public function __toString(): string
    {
        return MimeMessage::fromData($this->data);
    }

    /**
     * Refresh the parsed message and inferred size when the contents change.
     */
    protected function mergeData(array $attributes): void
    {
        $previous = $this->data;
        $this->data = $previous->merge($attributes);

        $contentChanged = ! $this->data->hasSameContentAs($previous);

        if ($contentChanged) {
            $this->message = null;
        }

        if ($contentChanged || is_null($this->data->size())) {
            $this->data = $this->data->merge(['RFC822.SIZE' => strlen((string) $this)]);
        }
    }
}
