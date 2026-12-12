<?php

namespace DirectoryTree\ImapEngine\Connection\Responses\Data;

use DirectoryTree\ImapEngine\Connection\Tokens\Token;

class ResponseCodeData extends Data
{
    /**
     * Get the uppercase response code name, if present.
     */
    public function name(): ?string
    {
        $name = $this->first();

        return $name instanceof Token ? strtoupper($name->value) : null;
    }

    /**
     * Get the group as a string.
     */
    public function __toString(): string
    {
        return sprintf('[%s]', implode(
            ' ', array_map('strval', $this->tokens)
        ));
    }
}
