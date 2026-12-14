<?php

namespace DirectoryTree\ImapEngine;

use DirectoryTree\ImapEngine\Connection\Responses\Data\Data;
use DirectoryTree\ImapEngine\Connection\Responses\Data\ListData;
use DirectoryTree\ImapEngine\Connection\Responses\Data\ResponseCodeData;
use DirectoryTree\ImapEngine\Connection\Responses\UntaggedResponse;
use DirectoryTree\ImapEngine\Connection\Tokens\EmailAddress;
use DirectoryTree\ImapEngine\Connection\Tokens\Nil;
use DirectoryTree\ImapEngine\Connection\Tokens\Token;
use DirectoryTree\ImapEngine\Exceptions\RuntimeException;
use DirectoryTree\ImapEngine\MessageData\FetchItemInterface;
use Illuminate\Contracts\Support\Arrayable;
use LogicException;

class FetchedMessageData implements Arrayable
{
    /**
     * Constructor.
     */
    public function __construct(
        protected array $attributes = [],
        protected ?int $sequenceNumber = null,
    ) {
        $this->attributes = array_change_key_case($attributes, CASE_UPPER);

        foreach ($this->attributes as $key => $value) {
            $this->attributes[$key] = $this->castAttribute($key, $value);
        }
    }

    /**
     * Create message data from an IMAP FETCH response.
     */
    public static function fromResponse(UntaggedResponse $response): static
    {
        $data = $response->tokenAt(3);

        if (! $data instanceof ListData) {
            throw new RuntimeException(sprintf(
                'Expected instance of %s at index 3 in FETCH response, got %s',
                ListData::class,
                get_debug_type($data)
            ));
        }

        $tokens = $data->tokens();

        $attributes = [];

        for ($index = 0; $index < count($tokens);) {
            $key = strtoupper($tokens[$index++]->value);

            // Section specifiers and partial offsets belong to the attribute
            // name, not its value. Keep them so multiple sections can coexist.
            if (
                in_array($key, ['BODY', 'BINARY', 'BINARY.SIZE'])
                && ($tokens[$index] ?? null) instanceof ResponseCodeData
            ) {
                $key .= strtoupper((string) $tokens[$index++]);

                if (($tokens[$index] ?? null) instanceof EmailAddress) {
                    $key .= (string) $tokens[$index++];
                }
            }

            $attributes[$key] ??= $tokens[$index];
            $index++;
        }

        return new static(
            $attributes,
            sequenceNumber: $response->number(),
        );
    }

    /**
     * Determine if an attribute was returned, including an explicit NIL value.
     */
    public function has(FetchItemInterface|string $key): bool
    {
        return array_key_exists($this->normalizeKey($key), $this->attributes);
    }

    /**
     * Get an attribute as a PHP value.
     */
    public function get(FetchItemInterface|string $key, mixed $default = null): mixed
    {
        $key = $this->normalizeKey($key);

        return array_key_exists($key, $this->attributes)
            ? $this->value($this->attributes[$key])
            : $default;
    }

    /**
     * Create a copy containing the given attributes, leaving omitted values intact.
     */
    public function merge(array|self $attributes): static
    {
        $data = is_array($attributes) ? new static($attributes) : $attributes;

        $merged = clone $this;
        $merged->attributes = array_replace($this->attributes, $data->attributes);
        $merged->sequenceNumber = $data->sequenceNumber ?? $this->sequenceNumber;

        return $merged;
    }

    /**
     * Get the message sequence number.
     */
    public function sequenceNumber(): ?int
    {
        return $this->sequenceNumber;
    }

    /**
     * Get the message UID.
     *
     * @throws LogicException When the UID was not fetched.
     */
    public function uid(): int
    {
        return $this->get('UID') ?? throw new LogicException('The message UID was not fetched.');
    }

    /**
     * Get the message flags.
     */
    public function flags(): array
    {
        return $this->get('FLAGS') ?? [];
    }

    /**
     * Get the message headers.
     */
    public function head(): string
    {
        return $this->get('BODY[HEADER]') ?? '';
    }

    /**
     * Get the message text body.
     */
    public function body(): string
    {
        return $this->get('BODY[TEXT]') ?? '';
    }

    /**
     * Determine if the message headers and text body are identical.
     */
    public function hasSameContentAs(self $other): bool
    {
        return $this->head() === $other->head()
            && $this->body() === $other->body();
    }

    /**
     * Get the message size in bytes.
     */
    public function size(): ?int
    {
        return $this->get('RFC822.SIZE');
    }

    /**
     * Get the message body structure tokens.
     */
    public function bodyStructure(): ?ListData
    {
        $structure = $this->attributes['BODYSTRUCTURE'] ?? null;

        return $structure instanceof ListData ? $structure : null;
    }

    /**
     * Get the message modification sequence.
     */
    public function modSequence(): ?int
    {
        return $this->get('MODSEQ')[0] ?? null;
    }

    /**
     * Get all returned attributes as PHP values.
     */
    public function toArray(): array
    {
        return array_map($this->value(...), $this->attributes);
    }

    /**
     * Create a message for the given folder.
     */
    public function toMessage(FolderInterface $folder): Message
    {
        $this->uid();

        return new Message($folder, $this);
    }

    /**
     * Resolve the response key for a fetch item or attribute name.
     */
    protected function normalizeKey(FetchItemInterface|string $key): string
    {
        return strtoupper($key instanceof FetchItemInterface ? $key->key() : $key);
    }

    /**
     * Cast known numeric attributes while preserving extension values.
     */
    protected function castAttribute(string $key, mixed $value): mixed
    {
        return match (true) {
            is_null($value), $value instanceof Nil => null,
            $key === 'UID', $key === 'RFC822.SIZE', str_starts_with($key, 'BINARY.SIZE[') => (int) $this->value($value),
            $key === 'MODSEQ' => array_map('intval', $this->value($value)),
            default => $value,
        };
    }

    /**
     * Convert protocol tokens to PHP values without losing nested lists or NIL.
     */
    protected function value(mixed $value): mixed
    {
        return match (true) {
            $value instanceof Nil => null,
            $value instanceof Data => array_map($this->value(...), $value->tokens()),
            $value instanceof Token => $value->value,
            is_array($value) => array_map($this->value(...), $value),
            default => $value,
        };
    }
}
