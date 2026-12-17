<?php

namespace DirectoryTree\ImapEngine\Connection\Responses;

use DirectoryTree\ImapEngine\Connection\Responses\Data\ResponseCodeData;

class MessageResponseParser
{
    /**
     * Get the destination UID for a single copied or moved message.
     */
    public static function getUidFromCopy(TaggedResponse $response): ?int
    {
        $uid = static::copyUid($response);

        if ($uid !== null || ! $response instanceof TransferResponse) {
            return $uid;
        }

        foreach ($response->untagged as $reply) {
            if ($uid = static::copyUid($reply)) {
                return $uid;
            }
        }

        return null;
    }

    /**
     * Read a single UID from a successful COPYUID response, ignoring UID sets.
     */
    protected static function copyUid(TaggedResponse|UntaggedResponse $response): ?int
    {
        $code = $response->tokenAt(2);

        if (! $code instanceof ResponseCodeData
            || strtoupper($response->tokenAt(1)->value) !== 'OK'
            || strtoupper($code->first()->value ?? '') !== 'COPYUID') {
            return null;
        }

        $uid = $code->tokenAt(3)?->value;

        return $uid && ctype_digit($uid) ? (int) $uid : null;
    }
}
