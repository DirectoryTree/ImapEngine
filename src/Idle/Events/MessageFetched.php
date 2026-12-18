<?php

namespace DirectoryTree\ImapEngine\Idle\Events;

use DirectoryTree\Imap\Collections\ResponseCollection;
use DirectoryTree\Imap\FetchResult;

class MessageFetched extends ResponseEvent
{
    /**
     * Get the message sequence number. This is not a UID.
     */
    public function sequenceNumber(): int
    {
        return $this->response->number();
    }

    /**
     * Get the parsed message data from this FETCH response.
     */
    public function changes(): FetchResult
    {
        return FetchResult::fromResponses(new ResponseCollection([$this->response]));
    }
}
