<?php

namespace DirectoryTree\ImapEngine\Support;

use InvalidArgumentException;

class Assert
{
    /**
     * Ensure the search text is valid UTF-8.
     */
    public static function isValidUtf8(string $value): void
    {
        if (! mb_check_encoding($value, 'UTF-8')) {
            throw new InvalidArgumentException('IMAP search text must be valid UTF-8.');
        }
    }

    /**
     * Ensure command syntax cannot contain control characters.
     */
    public static function hasNoControlCharacters(string $token): void
    {
        if (preg_match('/[\x00-\x1F\x7F]/', $token)) {
            throw new InvalidArgumentException('IMAP command syntax cannot contain control characters.');
        }
    }

    /**
     * Ensure a flag contains a valid IMAP atom.
     */
    public static function isValidFlag(string $flag): void
    {
        $atom = str_starts_with($flag, '\\') ? substr($flag, 1) : $flag;

        if (! static::isAtom($atom)) {
            throw new InvalidArgumentException('Invalid IMAP flag.');
        }
    }

    /**
     * Ensure a search keyword contains a valid IMAP atom.
     *
     * @throws InvalidArgumentException
     */
    public static function isValidKeyword(string $keyword): void
    {
        if (! static::isAtom($keyword)) {
            throw new InvalidArgumentException('Invalid IMAP keyword.');
        }
    }

    /**
     * Ensure a header field name contains only printable ASCII excluding spaces and colons.
     */
    public static function isValidHeaderName(string $header): void
    {
        if (! preg_match('/\A[\x21-\x39\x3B-\x7E]+\z/', $header)) {
            throw new InvalidArgumentException('Invalid IMAP header field name.');
        }
    }

    /**
     * Determine if the value is a valid IMAP atom.
     *
     * @see https://www.rfc-editor.org/rfc/rfc9051#section-9
     */
    public static function isAtom(string $value): bool
    {
        return $value !== '' && ! preg_match('/[^\x21-\x7E]/', $value) && strpbrk($value, '(){%*"\\]') === false;
    }

    /**
     * Ensure a sequence set contains valid message numbers and ranges.
     */
    public static function isValidSequenceSet(string $set): void
    {
        if (! preg_match('/\A(?:[1-9][0-9]*|\*)(?::(?:[1-9][0-9]*|\*))?(?:,(?:[1-9][0-9]*|\*)(?::(?:[1-9][0-9]*|\*))?)*\z/', $set)) {
            throw new InvalidArgumentException('Invalid IMAP sequence set.');
        }
    }
}
