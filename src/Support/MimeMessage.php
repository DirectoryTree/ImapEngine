<?php

namespace DirectoryTree\ImapEngine\Support;

use DirectoryTree\Imap\FetchedMessageData;
use DirectoryTree\ImapEngine\BodyStructurePart;

class MimeMessage
{
    /**
     * Split a raw message at the first blank line, keeping the separator in the headers.
     */
    public static function split(string $contents): array
    {
        $parts = preg_split('/^(\r?\n)/m', $contents, 2, PREG_SPLIT_DELIM_CAPTURE);

        if (count($parts) === 1) {
            return ['BODY[HEADER]' => $contents];
        }

        [$headers, $separator, $body] = $parts;

        return ['BODY[HEADER]' => $headers.$separator, 'BODY[TEXT]' => $body];
    }

    /**
     * Expose the headers and text of a complete BODY[] response.
     */
    public static function withSections(FetchedMessageData $data): FetchedMessageData
    {
        $contents = $data->get('BODY[]');

        if (is_null($contents)) {
            return $data;
        }

        return $data->merge(static::split($contents) + ['BODY[TEXT]' => '']);
    }

    /**
     * Keep a cached complete message in sync when its headers or text change.
     */
    public static function merge(FetchedMessageData $current, FetchedMessageData $data): FetchedMessageData
    {
        $merged = $current->merge(static::withSections($data));

        if ($current->has('BODY[]') && ! $data->has('BODY[]') && ! $current->hasSameContentAs($merged)) {
            return $merged->merge(['BODY[]' => static::fromData($merged)]);
        }

        return $merged;
    }

    /**
     * Assemble the fetched headers and body without changing the body bytes.
     */
    public static function fromData(FetchedMessageData $data): string
    {
        $headers = $data->head();
        $body = $data->body();

        if ($body === '') {
            return $headers;
        }

        if ($headers === '') {
            return "\r\n".$body;
        }

        if (! preg_match('/^\r?\n\z/m', $headers)) {
            $headers = rtrim($headers, "\r\n")."\r\n\r\n";
        }

        return $headers.$body;
    }

    /**
     * Build a minimal MIME message from body structure metadata and raw content.
     */
    public static function make(BodyStructurePart $part, string $content): string
    {
        $headers = ["Content-Type: {$part->contentType()}"];

        if ($charset = $part->charset()) {
            $headers[0] .= "; charset=\"{$charset}\"";
        }

        if ($encoding = $part->encoding()) {
            $headers[] = "Content-Transfer-Encoding: {$encoding}";
        }

        return implode("\r\n", $headers)."\r\n\r\n".$content;
    }
}
