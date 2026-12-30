<?php

namespace DirectoryTree\ImapEngine\Support;

use DirectoryTree\Imap\Support\Str;
use DirectoryTree\ImapEngine\MailboxInterface;

class FolderPath
{
    /**
     * Encode a UTF-8 folder path for the current IMAP session.
     *
     * @see https://www.rfc-editor.org/rfc/rfc9051#appendix-A.1
     */
    public static function encode(MailboxInterface $mailbox, string $path): string
    {
        if (Str::isAscii($path) && ! str_contains($path, '&')) {
            return $path;
        }

        return $mailbox->capabilities()->usesUtf8() ? $path : Str::toImapUtf7($path);
    }

    /**
     * Decode a folder path from a LIST response into UTF-8.
     */
    public static function decode(MailboxInterface $mailbox, string $path): string
    {
        if (! str_contains($path, '&')) {
            return $path;
        }

        return $mailbox->capabilities()->usesUtf8() ? $path : Str::fromImapUtf7($path);
    }
}
