<?php

namespace DirectoryTree\ImapEngine\Connection\Responses;

class MessageResponseParser
{
    /**
     * Get the UID from a tagged move or copy response.
     */
    public static function getUidFromCopy(TaggedResponse $response): ?int
    {
        if (! $value = $response->code()?->tokenAt(3)?->value) {
            return null;
        }

        return (int) $value;
    }
}
