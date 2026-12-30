<?php

namespace DirectoryTree\ImapEngine;

use DirectoryTree\Imap\Connection\Responses\Data\ListData;
use DirectoryTree\Imap\Connection\Tokens\Nil;
use DirectoryTree\Imap\Connection\Tokens\Token;
use DirectoryTree\ImapEngine\Support\MimeParameterParser;
use DirectoryTree\ImapEngine\Support\Str;
use Illuminate\Contracts\Support\Arrayable;
use JsonSerializable;

class BodyStructurePart implements Arrayable, JsonSerializable
{
    /**
     * Constructor.
     *
     * @param  BodyStructurePart[]  $parts
     */
    public function __construct(
        protected ?string $partNumber,
        protected string $type,
        protected string $subtype,
        protected array $parameters = [],
        protected ?string $id = null,
        protected ?string $description = null,
        protected ?string $encoding = null,
        protected ?int $size = null,
        protected ?int $lines = null,
        protected ?ContentDisposition $disposition = null,
        protected array $parts = [],
    ) {}

    /**
     * Parse a MIME part and its children from a BODYSTRUCTURE response.
     */
    public static function fromListData(ListData $data, ?string $partNumber = null): static
    {
        return $data->first() instanceof ListData
            ? static::parseMultipart($data, $partNumber)
            : static::parseSinglePart($data, $partNumber ?? '1');
    }

    /**
     * Get the IMAP part number. The root of a multipart message is unnumbered.
     */
    public function partNumber(): ?string
    {
        return $this->partNumber;
    }

    /**
     * Get the direct child parts.
     *
     * @return BodyStructurePart[]
     */
    public function parts(): array
    {
        return $this->parts;
    }

    /**
     * Get the MIME type (e.g., "text", "image", "multipart").
     */
    public function type(): string
    {
        return $this->type;
    }

    /**
     * Get the MIME subtype (e.g., "plain", "html", "jpeg", "mixed").
     */
    public function subtype(): string
    {
        return $this->subtype;
    }

    /**
     * Get the full content type (e.g., "text/plain", "multipart/alternative").
     */
    public function contentType(): string
    {
        return "{$this->type}/{$this->subtype}";
    }

    /**
     * Get the parameters (e.g., charset, boundary).
     */
    public function parameters(): array
    {
        return $this->parameters;
    }

    /**
     * Get a specific parameter value.
     */
    public function parameter(string $name): ?string
    {
        return $this->parameters[strtolower($name)] ?? null;
    }

    /**
     * Get the multipart boundary.
     */
    public function boundary(): ?string
    {
        return $this->parameter('boundary');
    }

    /**
     * Get the content ID.
     */
    public function id(): ?string
    {
        return $this->id;
    }

    /**
     * Get the content description.
     */
    public function description(): ?string
    {
        return $this->description;
    }

    /**
     * Get the content transfer encoding.
     */
    public function encoding(): ?string
    {
        return $this->encoding;
    }

    /**
     * Get the size in bytes.
     */
    public function size(): ?int
    {
        return $this->size;
    }

    /**
     * Get the number of lines (for text parts).
     */
    public function lines(): ?int
    {
        return $this->lines;
    }

    /**
     * Get the content disposition.
     */
    public function disposition(): ?ContentDisposition
    {
        return $this->disposition;
    }

    /**
     * Get the filename from disposition parameters.
     */
    public function filename(): ?string
    {
        return $this->disposition?->filename() ?? $this->parameter('name');
    }

    /**
     * Get the charset from parameters.
     */
    public function charset(): ?string
    {
        return $this->parameters['charset'] ?? null;
    }

    /**
     * Determine if this is a multipart container.
     */
    public function isMultipart(): bool
    {
        return $this->type === 'multipart';
    }

    /**
     * Determine if this is a text part.
     */
    public function isText(): bool
    {
        return $this->type === 'text' && $this->subtype === 'plain';
    }

    /**
     * Determine if this is an HTML part.
     */
    public function isHtml(): bool
    {
        return $this->type === 'text' && $this->subtype === 'html';
    }

    /**
     * Determine if this is an attachment.
     */
    public function isAttachment(): bool
    {
        if ($this->disposition?->isAttachment()) {
            return true;
        }

        // Inline parts are not attachments.
        if ($this->disposition?->isInline()) {
            return false;
        }

        // Consider non-text/html parts with filenames as attachments.
        if ($this->filename() && ! $this->isText() && ! $this->isHtml()) {
            return true;
        }

        return false;
    }

    /**
     * Determine if this is an inline part.
     */
    public function isInline(): bool
    {
        return $this->disposition?->isInline() ?? false;
    }

    /**
     * Get the array representation.
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'type' => $this->type,
            'size' => $this->size,
            'lines' => $this->lines,
            'subtype' => $this->subtype,
            'encoding' => $this->encoding,
            'parameters' => $this->parameters,
            'part_number' => $this->partNumber,
            'description' => $this->description,
            'content_type' => $this->contentType(),
            'disposition' => $this->disposition?->toArray(),
            'parts' => array_map(fn (self $part): array => $part->toArray(), $this->parts),
        ];
    }

    /**
     * Get the JSON representation.
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    /**
     * Parse the child parts that precede the multipart subtype and parameters.
     *
     * @see https://www.rfc-editor.org/rfc/rfc9051#section-6.4.5.1
     */
    protected static function parseMultipart(ListData $data, ?string $partNumber): static
    {
        $parts = [];

        foreach ($data->tokens() as $index => $token) {
            if (! $token instanceof ListData) {
                break;
            }

            $number = (string) ($index + 1);

            $parts[] = static::fromListData($token, $partNumber ? "{$partNumber}.{$number}" : $number);
        }

        $offset = count($parts);

        return new static(
            partNumber: $partNumber,
            type: 'multipart',
            subtype: strtolower(static::tokenValueAt($data, $offset) ?? 'mixed'),
            parameters: static::parametersAt($data, $offset + 1),
            disposition: ContentDisposition::parse($data->tokens(), $offset + 2),
            parts: $parts,
        );
    }

    /**
     * Parse the fields of a single MIME part.
     */
    protected static function parseSinglePart(ListData $data, string $partNumber): static
    {
        $description = static::tokenValueAt($data, 4);

        return new static(
            partNumber: $partNumber,
            type: strtolower(static::tokenValueAt($data, 0) ?? 'text'),
            subtype: strtolower(static::tokenValueAt($data, 1) ?? 'plain'),
            parameters: static::parametersAt($data, 2),
            id: static::tokenValueAt($data, 3),
            description: is_null($description) ? null : Str::decodeMimeHeader($description),
            encoding: static::tokenValueAt($data, 5),
            size: static::tokenIntValueAt($data, 6),
            lines: static::tokenIntValueAt($data, 7),
            disposition: ContentDisposition::parse($data->tokens()),
        );
    }

    /**
     * Parse a list of MIME parameters.
     */
    protected static function parametersAt(ListData $data, int $index): array
    {
        $parameters = $data->tokenAt($index);

        return $parameters instanceof ListData
            ? MimeParameterParser::parse($parameters->toKeyValuePairs())
            : [];
    }

    /**
     * Read a scalar field from the body structure.
     */
    protected static function tokenValueAt(ListData $data, int $index): ?string
    {
        $token = $data->tokenAt($index);

        return $token instanceof Token && ! $token instanceof Nil ? $token->value() : null;
    }

    /**
     * Read an integer field from the body structure.
     */
    protected static function tokenIntValueAt(ListData $data, int $index): ?int
    {
        $value = static::tokenValueAt($data, $index);

        return is_null($value) ? null : (int) $value;
    }
}
