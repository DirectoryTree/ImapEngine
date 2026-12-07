<?php

namespace DirectoryTree\ImapEngine\Connection;

use DirectoryTree\ImapEngine\Connection\Wheres\BasicWhere;
use DirectoryTree\ImapEngine\Connection\Wheres\NestedWhere;
use DirectoryTree\ImapEngine\Connection\Wheres\WhereClauseInterface;
use DirectoryTree\ImapEngine\Support\Assert;
use DirectoryTree\ImapEngine\Support\Str;
use InvalidArgumentException;

/**
 * Compile IMAP search conditions into command tokens.
 */
class ImapSearchGrammar
{
    /**
     * Compile criteria for transmission to the server.
     *
     * @param  list<WhereClauseInterface>  $wheres
     */
    public function compile(array $wheres): CompiledSearch
    {
        $charset = null;
        $parts = [];

        foreach ($wheres as $where) {
            $expression = match (true) {
                $where instanceof BasicWhere => $this->compileBasic($where),
                $where instanceof NestedWhere => $where->query->compile(),
            };

            if (! $expression->parts) {
                continue;
            }

            $charset ??= $expression->charset;

            if (! $parts) {
                $parts = $expression->parts;
            } elseif ($where->isOr()) {
                $parts = ['OR (', ...$parts, ') (', ...$expression->parts, ')'];
            } else {
                array_push($parts, ' ', ...$expression->parts);
            }
        }

        if (is_string($parts[0] ?? null)) {
            $parts[0] = ltrim($parts[0], ' ');
        }

        $last = array_key_last($parts);

        if (is_string($parts[$last] ?? null)) {
            $parts[$last] = rtrim($parts[$last], ' ');
        }

        return new CompiledSearch($parts, $charset);
    }

    /**
     * Compile a basic where condition.
     */
    protected function compileBasic(BasicWhere $where): CompiledSearch
    {
        $key = strtoupper($where->key);
        $part = ($where->not ? 'NOT ' : '').$key;
        $value = $where->value;

        if (! is_null($where->header)) {
            $header = strtoupper($where->header);

            $part .= ' '.(Assert::isAtom($header) ? $header : Str::literal($header));
        }

        if ($value instanceof RawQueryValue) {
            return new CompiledSearch([$part.' '.$value->value]);
        }

        if ($value === null) {
            return new CompiledSearch([$part]);
        }

        if ($key === 'KEYWORD' || $key === 'UNKEYWORD') {
            Assert::isValidKeyword($value);

            return new CompiledSearch([$part.' '.$value]);
        }

        if (in_array($key, ['BCC', 'BODY', 'CC', 'FROM', 'HEADER', 'SUBJECT', 'TEXT', 'TO'], true)) {
            $nonAscii = preg_match('/[^\x00-\x7F]/u', $value);

            if ($nonAscii === false) {
                throw new InvalidArgumentException('IMAP search text must be valid UTF-8.');
            }

            return new CompiledSearch([$part.' ', Str::literal($value)], $nonAscii ? 'UTF-8' : null);
        }

        Assert::hasNoControlCharacters($value);

        return new CompiledSearch([$part.' "'.Str::toImapUtf7(Str::escape($value)).'"']);
    }
}
