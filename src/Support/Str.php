<?php

namespace DirectoryTree\ImapEngine\Support;

class Str
{
    /**
     * Prefix a string with the given prefix if it does not already start with it.
     */
    public static function prefix(string $value, string $prefix): string
    {
        return str_starts_with($value, $prefix) ? $value : $prefix.$value;
    }

    /**
     * Determine if a given string matches a given pattern.
     */
    public static function is(array|string $pattern, string $value, bool $ignoreCase = false): bool
    {
        if (! is_iterable($pattern)) {
            $pattern = [$pattern];
        }

        foreach ($pattern as $pattern) {
            $pattern = (string) $pattern;

            // If the given value is an exact match we can of course return true right
            // from the beginning. Otherwise, we will translate asterisks and do an
            // actual pattern match against the two strings to see if they match.
            if ($pattern === '*' || $pattern === $value) {
                return true;
            }

            if ($ignoreCase && mb_strtolower($pattern) === mb_strtolower($value)) {
                return true;
            }

            $pattern = preg_quote($pattern, '#');

            // Asterisks are translated into zero-or-more regular expression wildcards
            // to make it convenient to check if the strings starts with the given
            // pattern such as "library/*", making any string check convenient.
            $pattern = str_replace('\*', '.*', $pattern);

            if (preg_match('#^'.$pattern.'\z#'.($ignoreCase ? 'isu' : 'su'), $value) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * Decode MIME-encoded header values.
     */
    public static function decodeMimeHeader(string $value): string
    {
        if (empty($value)) {
            return $value;
        }

        if (! str_contains($value, '=?')) {
            return $value;
        }

        if ($decoded = iconv_mime_decode($value, ICONV_MIME_DECODE_CONTINUE_ON_ERROR, 'UTF-8')) {
            return $decoded;
        }

        return $value;
    }
}
