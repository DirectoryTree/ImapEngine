<?php

namespace DirectoryTree\ImapEngine\Connection\Responses;

use DirectoryTree\ImapEngine\Collections\ResponseCollection;

/**
 * The tagged completion of a COPY or MOVE and its accompanying replies.
 */
class TransferResponse extends TaggedResponse
{
    /**
     * @param  ResponseCollection<array-key, UntaggedResponse>  $untagged
     */
    public function __construct(TaggedResponse $response, public readonly ResponseCollection $untagged)
    {
        parent::__construct($response->tokens());
    }
}
