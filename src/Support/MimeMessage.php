<?php

namespace DirectoryTree\ImapEngine\Support;

use DirectoryTree\Imap\FetchedMessageData;
use DirectoryTree\ImapEngine\BodyStructurePart;

class MimeMessage
{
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
