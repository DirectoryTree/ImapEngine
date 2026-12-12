<?php

namespace DirectoryTree\ImapEngine;

use DirectoryTree\ImapEngine\Collections\ResponseCollection;
use DirectoryTree\ImapEngine\Connection\Responses\MessageResponseParser;
use DirectoryTree\ImapEngine\Connection\Responses\TaggedResponse;

class TransferResult
{
    /**
     * Constructor.
     */
    public function __construct(
        protected TaggedResponse $response,
        protected ResponseCollection $responses,
    ) {}

    /**
     * Get the destination UID for a single copied or moved message.
     *
     * @see https://www.rfc-editor.org/rfc/rfc6851#section-4.3
     */
    public function uid(): ?int
    {
        if ($uid = MessageResponseParser::getUidFromCopy($this->response)) {
            return $uid;
        }

        foreach ($this->responses->untagged('OK') as $response) {
            if ($uid = MessageResponseParser::getUidFromCopy($response)) {
                return $uid;
            }
        }

        return null;
    }

    /**
     * Get the tagged response that completed the COPY or MOVE command.
     */
    public function response(): TaggedResponse
    {
        return $this->response;
    }

    /**
     * Get the raw IMAP responses.
     */
    public function responses(): ResponseCollection
    {
        return $this->responses;
    }
}
