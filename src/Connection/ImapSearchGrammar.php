<?php

namespace DirectoryTree\ImapEngine\Connection;

use DirectoryTree\Imap\Connection\CommandArgument;
use DirectoryTree\Imap\Support\Assert;
use DirectoryTree\Imap\Support\Str;
use DirectoryTree\ImapEngine\Connection\Wheres\BasicWhere;
use DirectoryTree\ImapEngine\Connection\Wheres\NestedWhere;
use DirectoryTree\ImapEngine\Connection\Wheres\WhereClauseInterface;
use DirectoryTree\ImapEngine\Enums\ImapSearchKey;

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

        if ($last !== null && is_string($parts[$last])) {
            $parts[$last] = rtrim($parts[$last], ' ');
        }

        return new CompiledSearch($parts, $charset);
    }

    /**
     * Compile a basic where condition.
     */
    protected function compileBasic(BasicWhere $where): CompiledSearch
    {
        $key = $where->key;
        $part = ($where->not ? 'NOT ' : '').strtoupper($key->value);
        $value = $where->value;

        if (! is_null($where->header)) {
            $header = strtoupper($where->header);

            $part .= ' '.(Assert::isAtom($header) ? $header : CommandArgument::literal($header));
        }

        if ($value instanceof RawQueryValue) {
            return new CompiledSearch([$part.' '.$value->value]);
        }

        if (is_null($value)) {
            return new CompiledSearch([$part]);
        }

        if (in_array($key, [ImapSearchKey::Keyword, ImapSearchKey::Unkeyword], true)) {
            Assert::isValidKeyword($value);

            return new CompiledSearch([$part.' '.$value]);
        }

        if ($key instanceof ImapSearchKey && $key->isTextSearch()) {
            Assert::isValidUtf8($value);

            return new CompiledSearch(
                [$part.' ', CommandArgument::literal($value)],
                Str::isAscii($value) ? null : 'UTF-8',
            );
        }

        Assert::hasNoControlCharacters($value);

        return new CompiledSearch([$part.' "'.Str::toImapUtf7(Str::escape($value)).'"']);
    }
}
