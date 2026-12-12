<?php

namespace DirectoryTree\ImapEngine\Idle\Events;

use DirectoryTree\ImapEngine\Connection\Responses\UntaggedResponse;

abstract class ResponseEvent implements EventInterface
{
    /**
     * Constructor.
     */
    public function __construct(
        protected string $folder,
        protected UntaggedResponse $response,
    ) {}

    /**
     * Get the folder path.
     */
    public function folder(): string
    {
        return $this->folder;
    }

    /**
     * Get the protocol response type.
     */
    public function type(): string
    {
        return $this->response->name();
    }

    /**
     * Get the original server response.
     */
    public function response(): UntaggedResponse
    {
        return $this->response;
    }
}
