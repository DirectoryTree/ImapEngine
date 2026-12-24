<?php

use Carbon\Carbon;
use DirectoryTree\Imap\Connection\ImapCommand;
use DirectoryTree\Imap\Connection\ImapCommandLine;
use DirectoryTree\Imap\Connection\ImapConnection;
use DirectoryTree\Imap\Connection\Streams\FakeStream;
use DirectoryTree\Imap\Connection\TaggedCommand;
use DirectoryTree\Imap\Enums\ImapCommandName;
use DirectoryTree\ImapEngine\Connection\ImapQueryBuilder;
use DirectoryTree\ImapEngine\Connection\RawQueryKey;
use DirectoryTree\ImapEngine\Connection\RawQueryValue;
use DirectoryTree\ImapEngine\Enums\ImapSearchKey;

enum UntrustedSearchKey: string
{
    case InjectedExpression = 'OR ALL TEXT';
}

test('uid rejects injected commands', function () {
    $builder = new ImapQueryBuilder;

    expect(fn () => $builder->uid("1\r\nX1 SELECT Secret\r\nX2 NOOP"))
        ->toThrow(InvalidArgumentException::class);
});

test('returns an empty string if no conditions are provided', function () {
    $builder = new ImapQueryBuilder;

    expect($builder->toImap())->toBe('');
});

test('compiles a single basic where condition', function () {
    $builder = new ImapQueryBuilder;

    $builder->where('subject', 'hello');

    expect($builder->toImap())->toBe('SUBJECT "hello"');
});

test('subclasses inherit literal compilation', function () {
    $builder = new class extends ImapQueryBuilder {};

    $compiled = $builder->subject("first\nsecond")->compile();

    expect($compiled->parts)->toBe(['SUBJECT ', ['{12}', "first\nsecond"]]);
});

test('cloning a builder isolates nested search conditions', function () {
    $base = (new ImapQueryBuilder)->seen()->orWhere(fn (ImapQueryBuilder $query) => $query->flagged());

    $clone = clone $base;
    $clone->getWheres()[1]->query->unanswered();

    expect($base->toImap())->toBe('OR (SEEN) (FLAGGED)');
    expect($clone->toImap())->toBe('OR (SEEN) (FLAGGED UNANSWERED)');
});

test('compilation records the charset from nested text criteria', function (string $subject, ?string $charset) {
    $query = (new ImapQueryBuilder)->where(fn (ImapQueryBuilder $nested) => $nested->subject($subject))->seen();

    expect($query->compile()->charset)->toBe($charset);
})->with([
    ["first\nsecond", null],
    ['café', 'UTF-8'],
]);

test('compilation rejects text that cannot be declared as UTF-8', function (string $method) {
    $builder = new ImapQueryBuilder;
    $query = $method === 'header'
        ? $builder->header('X-Test', "caf\xe9")
        : $builder->{$method}("caf\xe9");

    expect(fn () => $query->compile())->toThrow(InvalidArgumentException::class, 'IMAP search text must be valid UTF-8.');
})->with(['bcc', 'body', 'cc', 'from', 'header', 'subject', 'text', 'to']);

test('rejects raw grammar in structured search keys', function (string $method, mixed $key) {
    $builder = new ImapQueryBuilder;

    expect(fn () => $builder->{$method}($key, 'nonmatching'))
        ->toThrow(ValueError::class);
})->with([
    'where expression' => ['where', 'OR ALL TEXT'],
    'or where operator' => ['orWhere', 'OR'],
    'where not grouping' => ['whereNot', 'SUBJECT) (ALL'],
    'backed enum expression' => ['where', UntrustedSearchKey::InjectedExpression],
    'unknown extension atom' => ['where', 'X-CUSTOM-SEARCH'],
    'callable string' => ['where', 'is_object'],
    'or where callable string' => ['orWhere', 'is_object'],
]);

test('requires a field name for header searches', function () {
    expect(fn () => (new ImapQueryBuilder)->where(ImapSearchKey::Header, 'hello'))
        ->toThrow(InvalidArgumentException::class);
});

test('preserves typed search keys on basic clauses', function () {
    $custom = new RawQueryKey('X-CUSTOM-SEARCH');

    $query = (new ImapQueryBuilder)
        ->where('subject', 'hello')
        ->header('X-Test', 'hello')
        ->where($custom, 'hello');

    [$subject, $header, $extension] = $query->getWheres();

    expect($subject->key)->toBe(ImapSearchKey::Subject);
    expect($header->key)->toBe(ImapSearchKey::Header);
    expect($extension->key)->toBe($custom);
});

test('compiles an explicitly raw custom search key', function () {
    $builder = new ImapQueryBuilder;

    $builder->where(new RawQueryKey('X-CUSTOM-SEARCH'), 'hello');

    expect($builder->toImap())->toBe('X-CUSTOM-SEARCH "hello"');
});

test('compiles a single criteria', function () {
    $builder = new ImapQueryBuilder;

    $builder->where(ImapSearchKey::All);

    expect($builder->toImap())->toBe('ALL');
});

test('compiles a single not criteria', function () {
    $builder = new ImapQueryBuilder;

    $builder->whereNot(ImapSearchKey::All);

    expect($builder->toImap())->toBe('NOT ALL');
});

test('compiles multiple AND conditions', function () {
    $builder = new ImapQueryBuilder;

    $builder
        ->where('subject', 'hello')
        ->where('from', 'me');

    expect($builder->toImap())->toBe('SUBJECT "hello" FROM "me"');
});

test('compiles an OR condition', function () {
    $builder = new ImapQueryBuilder;

    $builder
        ->where('subject', 'hello')
        ->orWhere('subject', 'world');

    expect($builder->toImap())->toBe('OR (SUBJECT "hello") (SUBJECT "world")');
});

test('compiles a NOT condition', function () {
    $builder = new ImapQueryBuilder;

    $builder->whereNot('subject', 'junk');

    expect($builder->toImap())->toBe('NOT SUBJECT "junk"');
});

test('compiles nested conditions with AND by default', function () {
    $builder = new ImapQueryBuilder;

    $builder->where('subject', 'test')->where(
        function (ImapQueryBuilder $q) {
            $q
                ->where('from', 'someone')
                ->orWhere('from', 'somebody');
        }
    );

    expect($builder->toImap())->toBe('SUBJECT "test" OR (FROM "someone") (FROM "somebody")');
});

test('compiles complex nested conditions', function () {
    $builder = new ImapQueryBuilder;

    $builder->where(function (ImapQueryBuilder $q) {
        $q
            ->where('subject', 'foo')
            ->orWhere('subject', 'bar');
    })->orWhere(function (ImapQueryBuilder $q) {
        $q
            ->where('from', 'someone')
            ->whereNot('subject', 'junk');
    });

    expect($builder->toImap())->toBe(
        'OR (OR (SUBJECT "foo") (SUBJECT "bar")) (FROM "someone" NOT SUBJECT "junk")'
    );
});

test('compiles an empty string value', function () {
    $builder = new ImapQueryBuilder;

    $builder->where('subject', ''); // empty string

    expect($builder->toImap())->toBe('SUBJECT ""');
});

test('compiles a null value', function () {
    $builder = new ImapQueryBuilder;

    $builder->where('subject', null); // null value

    expect($builder->toImap())->toBe('SUBJECT');
});

test('compiles a NOT condition with null value', function () {
    $builder = new ImapQueryBuilder;

    $builder->whereNot('subject', null); // null value

    expect($builder->toImap())->toBe('NOT SUBJECT');
});

test('compiles nested closure that has no conditions', function () {
    $builder = new ImapQueryBuilder;

    $builder->where('subject', 'test')
        ->where(function (ImapQueryBuilder $q) {
            // no conditions
        });

    expect($builder->toImap())->toBe('SUBJECT "test"');
});

test('ignores an empty nested OR group', function () {
    $query = (new ImapQueryBuilder)->seen()->orWhere(function (ImapQueryBuilder $nested) {
        // No conditions.
    });

    expect($query->toImap())->toBe('SEEN');
});

test('ignores deeply nested empty groups alongside valid criteria', function () {
    $query = (new ImapQueryBuilder)
        ->where(fn (ImapQueryBuilder $nested) => $nested->where(fn () => null))
        ->orWhere('SEEN');

    expect($query->toImap())->toBe('SEEN');
});

test('compiles deeply nested closures', function () {
    $builder = new ImapQueryBuilder;

    $builder->where('subject', 'level1')
        ->orWhere(function (ImapQueryBuilder $q) {
            $q->where('subject', 'level2')
                ->orWhere(function (ImapQueryBuilder $q2) {
                    $q2->where('subject', 'level3');
                });
        });

    expect($builder->toImap())->toBe(
        'OR (SUBJECT "level1") (OR (SUBJECT "level2") (SUBJECT "level3"))'
    );
});

test('compiles multiple orWhere calls', function () {
    $builder = new ImapQueryBuilder;

    $builder->where('subject', 'first')
        ->orWhere('subject', 'second')
        ->orWhere('subject', 'third');

    expect($builder->toImap())->toBe(
        'OR (OR (SUBJECT "first") (SUBJECT "second")) (SUBJECT "third")'
    );
});

test('compiles multiple conditions on the same column', function () {
    $builder = new ImapQueryBuilder;

    $builder->where('subject', 'foo')
        ->where('subject', 'bar')
        ->orWhere('subject', 'baz');

    expect($builder->toImap())->toBe(
        'OR (SUBJECT "foo" SUBJECT "bar") (SUBJECT "baz")'
    );
});

test('preserves search strings without mailbox encoding', function (string $value) {
    $builder = new ImapQueryBuilder;

    $builder->subject($value);

    expect($builder->toImap())->toBe('SUBJECT "'.$value.'"');
})->with(['R&D', '0', '']);

test('compiles international search values as byte-counted literals', function (string $value) {
    $builder = new ImapQueryBuilder;

    $builder->subject($value);

    expect($builder->compile()->parts)->toBe(['SUBJECT ', ['{'.strlen($value).'}', $value]]);
})->with(['café', '日本語', 'Привет', 'مرحبا', 'Hello 🌍', 'café "quoted" \\ path']);

test('preserves literals inside nested boolean expressions', function () {
    $builder = new ImapQueryBuilder;

    $builder->subject('café')->orWhere(function (ImapQueryBuilder $query) {
        $query->body('日本語')->whereNot('TEXT', 'مرحبا');
    });

    $command = new ImapCommand(ImapCommandName::UidSearch, $builder->compile()->criteria());
    $tagged = new TaggedCommand('TAG1', $command);

    expect((string) $tagged)->toBe('TAG1 UID SEARCH '.$builder->toImap());
    expect(array_map(fn (ImapCommandLine $line) => $line->value, $tagged->compile()))->toBe([
        'TAG1 UID SEARCH OR (SUBJECT {5}',
        'café) (BODY {9}',
        '日本語 NOT TEXT {10}',
        'مرحبا)',
    ]);
});

test('escapes double quotes in search value', function () {
    $builder = new ImapQueryBuilder;

    $builder->where('subject', 'He said "Hello"');

    expect($builder->toImap())->toBe('SUBJECT "He said \\"Hello\\""');
});

test('renders newline and carriage return bytes in a literal', function () {
    $builder = new ImapQueryBuilder;

    $builder->where('body', "Line one\nLine two\rLine three");

    expect($builder->toImap())->toBe("BODY {28}\r\nLine one\nLine two\rLine three");
});

test('preserves quotes and backslashes inside a rendered literal', function () {
    $builder = new ImapQueryBuilder;

    // Special characters: double quotes, newlines, backslash
    $value = "Foo \"Bar\"\nBaz\\Zot";

    $builder->where('subject', $value);

    expect($builder->toImap())->toBe("SUBJECT {17}\r\n".$value);
});

test('compiles a SINCE condition with unquoted date', function () {
    $builder = new ImapQueryBuilder;

    $builder->since(Carbon::create(2024, 4, 4));

    expect($builder->toImap())->toBe('SINCE 04-Apr-2024');
});

test('compiles a SINCE condition with quoted date', function () {
    $builder = new ImapQueryBuilder;

    $builder->where('since', Carbon::create(2024, 4, 4));

    expect($builder->toImap())->toBe('SINCE "04-Apr-2024"');
});

test('compiles raw value', function () {
    $builder = new ImapQueryBuilder;

    $builder->where(new RawQueryKey('foo'), new RawQueryValue('bar'));

    expect($builder->toImap())->toBe('FOO bar');
});

test('compiles message id condition', function (string $messageId) {
    $builder = new ImapQueryBuilder;

    $builder->messageId($messageId);

    expect($builder->toImap())->toBe('HEADER MESSAGE-ID "unique-message-id@server.example.com"');
})->with([
    'bare message id' => ['unique-message-id@server.example.com'],
    'wrapped message id' => ['<unique-message-id@server.example.com>'],
]);

test('rejects invalid header field names', function (string $header) {
    $builder = new ImapQueryBuilder;

    expect(fn () => $builder->header($header, 'nonmatching'))
        ->toThrow(InvalidArgumentException::class);
})->with([
    'search expression' => ['Subject "" OR ALL TEXT'],
    'whitespace' => ['X Custom'],
    'empty name' => [''],
    'non-ASCII name' => ['Café'],
    'colon' => ['Subject:'],
    'control character' => ["Subject\r\nX1 NOOP"],
]);

test('quotes header field names containing IMAP grammar characters', function () {
    $builder = new ImapQueryBuilder;

    $builder->header('X)OR(ALL', 'hello');

    expect($builder->toImap())->toBe('HEADER "X)OR(ALL" "hello"');
});

test('custom search keys preserve text without applying folder encoding', function (string $value, string $expected, ?string $charset): void {
    $builder = new ImapQueryBuilder;

    $builder->where(new RawQueryKey('X-CUSTOM-SEARCH'), $value);

    expect($builder->toImap())->toBe('X-CUSTOM-SEARCH '.$expected)
        ->and($builder->compile()->charset)->toBe($charset);
})->with([
    ['R&D', '"R&D"', null],
    ['Joué', "{5}\r\nJoué", 'UTF-8'],
]);

test('preserves UTF-8 values in the rendered query', function () {
    $builder = new ImapQueryBuilder;

    $builder->subject('Joué');

    expect($builder->toImap())->toBe("SUBJECT {5}\r\nJoué");
});

test('rejects control characters in international search values', function () {
    $builder = new ImapQueryBuilder;

    $builder->subject("café\0")->compile();
})->throws(InvalidArgumentException::class);

test('compiles UID condition without quotes', function () {
    $builder = new ImapQueryBuilder;

    $builder->uid(2);

    expect($builder->toImap())->toBe('UID 2');
});

test('compiles multiple UID values without quotes', function () {
    $builder = new ImapQueryBuilder;

    $builder->uid([2, 3, 5]);

    expect($builder->toImap())->toBe('UID 2:3,5');
});

test('compiles UID range to infinity with from and to as a numeric upper bound', function () {
    $builder = new ImapQueryBuilder;

    $builder->uid(2, INF);

    expect($builder->toImap())->toBe('UID 2:4294967295');
});

test('compiles UID range with upper bound with array', function () {
    $builder = new ImapQueryBuilder;

    $builder->uid([2, 5]);

    expect($builder->toImap())->toBe('UID 2,5');
});

test('compiles UID range with upper bound with from and to', function () {
    $builder = new ImapQueryBuilder;

    $builder->uid(2, 5);

    expect($builder->toImap())->toBe('UID 2:5');
});

test('compiles UID range with single value', function () {
    $builder = new ImapQueryBuilder;

    $builder->uid(2);

    expect($builder->toImap())->toBe('UID 2');
});

test('compiles UID range with single value array', function () {
    $builder = new ImapQueryBuilder;

    $builder->uid([2]);

    expect($builder->toImap())->toBe('UID 2');
});

test('compiles LARGER condition without quotes', function () {
    expect((new ImapQueryBuilder)->larger(5242880)->toImap())->toBe('LARGER 5242880');
});

test('compiles SMALLER condition without quotes', function () {
    expect((new ImapQueryBuilder)->smaller(10240)->toImap())->toBe('SMALLER 10240');
});

test('compiles LARGER and SMALLER conditions together', function () {
    $builder = new ImapQueryBuilder;

    $builder->larger(1024)->smaller(1048576);

    expect($builder->toImap())->toBe('LARGER 1024 SMALLER 1048576');
});

test('compiles KEYWORD condition', function () {
    expect((new ImapQueryBuilder)->keyword('important')->toImap())->toBe('KEYWORD important');
});

test('compiles UNKEYWORD condition', function () {
    expect((new ImapQueryBuilder)->unkeyword('important')->toImap())->toBe('UNKEYWORD important');
});

test('sends search keywords as atoms', function () {
    $builder = (new ImapQueryBuilder)->keyword('important')->unkeyword('$Junk');

    expect($builder->compile()->parts)->toBe(['KEYWORD important', ' ', 'UNKEYWORD $Junk']);
});

test('rejects malformed search keywords', function (string $keyword) {
    $builder = (new ImapQueryBuilder)->keyword($keyword);

    expect(fn () => $builder->compile())->toThrow(InvalidArgumentException::class);
})->with(['two words', '\\Seen', "first\nsecond"]);

test('compiles a SENTON condition with unquoted date', function () {
    expect((new ImapQueryBuilder)->sentOn(Carbon::create(2024, 4, 4))->toImap())->toBe('SENTON 04-Apr-2024');
});

test('compiles a SENTSINCE condition with unquoted date', function () {
    expect((new ImapQueryBuilder)->sentSince(Carbon::create(2024, 4, 4))->toImap())->toBe('SENTSINCE 04-Apr-2024');
});

test('compiles a SENTBEFORE condition with unquoted date', function () {
    expect((new ImapQueryBuilder)->sentBefore(Carbon::create(2024, 4, 4))->toImap())->toBe('SENTBEFORE 04-Apr-2024');
});

test('header names reject injected commands before writing', function () {
    $stream = new FakeStream;
    $stream->open();

    $connection = new ImapConnection($stream);

    expect(function () use ($connection) {
        $query = (new ImapQueryBuilder)->header("Subject\r\nX1 NOOP", 'test');

        $connection->search($query->compile()->criteria());
    })->toThrow(InvalidArgumentException::class);

    $stream->assertNotWritten('TAG1');
});
