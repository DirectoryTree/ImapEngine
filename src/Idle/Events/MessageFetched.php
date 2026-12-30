<?php

namespace DirectoryTree\ImapEngine\Idle\Events;

use DirectoryTree\Imap\Collections\ResponseCollection;
use DirectoryTree\Imap\Enums\ImapResponseType;
use DirectoryTree\Imap\FetchResult;

class MessageFetched extends ResponseEvent
{
    /**
     * Get the message sequence number, or null for UIDFETCH responses.
     */
    public function sequenceNumber(): ?int
    {
        return $this->response->is(ImapResponseType::Fetch) ? $this->response->number() : null;
    }

    /**
     * Get the parsed message data from this FETCH response.
     */
    public function changes(): FetchResult
    {
        return FetchResult::fromResponses(new ResponseCollection([$this->response]));
    }
}
