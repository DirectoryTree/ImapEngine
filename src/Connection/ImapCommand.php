<?php

namespace DirectoryTree\ImapEngine\Connection;

use DirectoryTree\ImapEngine\Support\Assert;
use Stringable;

class ImapCommand implements Stringable
{
    /**
     * The compiled command lines.
     *
     * @var ImapCommandLine[]|null
     */
    protected ?array $compiled = null;

    /**
     * Constructor.
     *
     * @param  array<string|array{string, string}|ImapCommandArgument>  $tokens
     */
    public function __construct(
        protected string $tag,
        protected string $command,
        protected array $tokens = [],
    ) {}

    /**
     * Get the IMAP tag.
     */
    public function tag(): string
    {
        return $this->tag;
    }

    /**
     * Get the IMAP command.
     */
    public function command(): string
    {
        return $this->command;
    }

    /**
     * Get the IMAP tokens.
     *
     * @return array<string|array{string, string}|ImapCommandArgument>
     */
    public function tokens(): array
    {
        return $this->tokens;
    }

    /**
     * Compile the command into lines for transmission.
     *
     * @return ImapCommandLine[]
     */
    public function compile(): array
    {
        if (is_array($this->compiled)) {
            return $this->compiled;
        }

        $lines = [];

        Assert::hasNoControlCharacters($this->tag);
        Assert::hasNoControlCharacters($this->command);

        $line = trim("{$this->tag} {$this->command}");

        foreach ($this->parts() as $token) {
            if (is_array($token)) {
                // For tokens provided as arrays, the first element is a placeholder
                // (for example, "{20}") that signals a literal value will follow.
                // The second element holds the actual literal content.
                [$length, $literal] = $token;

                Assert::hasNoControlCharacters($length);

                $lines[] = new ImapCommandLine(
                    value: $line.$length,
                    synchronizing: ! str_contains($length, '+'),
                );

                $line = $literal;
            } else {
                Assert::hasNoControlCharacters($token);

                $line .= $token;
            }
        }

        $lines[] = new ImapCommandLine($line);

        return $this->compiled = $lines;
    }

    /**
     * Separate command arguments with spaces while preserving their internal syntax.
     *
     * @return iterable<string|array{string, string}>
     */
    protected function parts(): iterable
    {
        foreach ($this->tokens as $token) {
            yield ' ';

            if ($token instanceof ImapCommandArgument) {
                yield from $token->parts;
            } else {
                yield $token;
            }
        }
    }

    /**
     * Determine if the command contains sensitive arguments.
     */
    public function isSensitive(): bool
    {
        return in_array(strtoupper($this->command), ['LOGIN', 'AUTHENTICATE'], true);
    }

    /**
     * Get a redacted version of the command for safe exposure.
     */
    public function redacted(): ImapCommand
    {
        return new static($this->tag, $this->command, array_map(
            function (mixed $token) {
                return is_array($token)
                    ? array_map(fn () => '[redacted]', $token)
                    : '[redacted]';
            }, $this->tokens)
        );
    }

    /**
     * Get the command as a string.
     */
    public function __toString(): string
    {
        return implode("\r\n", $this->compile());
    }
}
