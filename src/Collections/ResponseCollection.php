<?php

namespace DirectoryTree\ImapEngine\Collections;

use DirectoryTree\ImapEngine\Connection\Responses\ContinuationResponse;
use DirectoryTree\ImapEngine\Connection\Responses\Response;
use DirectoryTree\ImapEngine\Connection\Responses\TaggedResponse;
use DirectoryTree\ImapEngine\Connection\Responses\UntaggedResponse;
use Illuminate\Support\Collection;

/**
 * @template TKey of array-key
 *
 * @template-covariant TValue
 *
 * @extends Collection<array-key, TValue>
 */
class ResponseCollection extends Collection
{
    /**
     * Filter the collection to only tagged responses.
     *
     * @return self<array-key, TaggedResponse>
     */
    public function tagged(): self
    {
        return $this->whereInstanceOf(TaggedResponse::class);
    }

    /**
     * Get untagged responses, optionally filtered by name.
     *
     * @return self<array-key, UntaggedResponse>
     */
    public function untagged(string ...$names): self
    {
        $names = array_map('strtoupper', $names);

        return $this->filter(
            fn (Response $response) => $response instanceof UntaggedResponse
                && (! $names || in_array($response->name(), $names, true))
        );
    }

    /**
     * Filter the collection to only continuation responses.
     *
     * @return self<array-key, ContinuationResponse>
     */
    public function continuation(): self
    {
        return $this->whereInstanceOf(ContinuationResponse::class);
    }

    /**
     * Filter the collection to only untagged FETCH responses.
     *
     * @return self<array-key, UntaggedResponse>
     */
    public function fetches(): self
    {
        return $this->untagged('FETCH');
    }

    /**
     * Filter the collection to only untagged VANISHED responses.
     *
     * @return self<array-key, UntaggedResponse>
     */
    public function vanished(): self
    {
        return $this->untagged('VANISHED');
    }
}
