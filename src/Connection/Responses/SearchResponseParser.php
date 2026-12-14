<?php

namespace DirectoryTree\ImapEngine\Connection\Responses;

use DirectoryTree\ImapEngine\Collections\ResponseCollection;
use DirectoryTree\ImapEngine\Connection\Responses\Data\ListData;
use DirectoryTree\ImapEngine\Connection\Tokens\Token;
use DirectoryTree\ImapEngine\Enums\ImapIdentifier;
use DirectoryTree\ImapEngine\Support\SequenceSet;
use Illuminate\Support\Collection;

/**
 * @see https://www.rfc-editor.org/rfc/rfc9051#section-7.3.4
 */
class SearchResponseParser
{
    /**
     * Find the SEARCH or ESEARCH response for the given command.
     */
    public static function findOrFail(ResponseCollection $responses, string $tag, ImapIdentifier $identifier): UntaggedResponse
    {
        return $responses->untagged('SEARCH', 'ESEARCH')->firstOrFail(
            function (UntaggedResponse $response) use ($tag, $identifier): bool {
                if ($response->name() === 'SEARCH') {
                    return true;
                }

                $correlator = $response->tokenAt(2);

                return $correlator instanceof ListData
                    && ($correlator->toKeyValuePairs()['tag'] ?? null) === $tag
                    && static::getIdentifierType($response) === $identifier;
            }
        );
    }

    /**
     * Get the UIDs or message numbers returned by SEARCH, ESEARCH, or SORT.
     *
     * @return Collection<int, int>
     */
    public static function identifiers(UntaggedResponse $response): Collection
    {
        if ($response->name() !== 'ESEARCH') {
            return new Collection(array_map(
                fn (Token $token): int => (int) $token->value,
                $response->data(),
            ));
        }

        // ESEARCH lists result pairs after the command tag and optional UID marker.
        $offset = static::getIdentifierType($response) === ImapIdentifier::Uid ? 4 : 3;

        foreach (array_chunk($response->tokensAfter($offset), 2) as [$key, $value]) {
            if (strtoupper($key->value) === 'ALL') {
                return SequenceSet::parse($value->value)->collect();
            }
        }

        return new Collection;
    }

    /**
     * Determine which identifiers the ESEARCH response contains.
     */
    protected static function getIdentifierType(UntaggedResponse $response): ImapIdentifier
    {
        return strtoupper((string) $response->tokenAt(3)) === 'UID'
            ? ImapIdentifier::Uid
            : ImapIdentifier::MessageNumber;
    }
}
