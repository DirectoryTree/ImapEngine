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
        $replies = $response instanceof TransferResponse
            ? [$response, ...$response->untagged]
            : [$response];

        foreach ($replies as $reply) {
            $code = $reply->tokenAt(2);

            if (! $code instanceof ResponseCodeData
                || strtoupper($reply->tokenAt(1)->value) !== 'OK'
                || strtoupper($code->first()->value ?? '') !== 'COPYUID') {
                continue;
            }

            $uid = $code->tokenAt(3)?->value;

            if ($uid && ctype_digit($uid)) {
                return (int) $uid;
            }
        }

        return null;
    }
}
