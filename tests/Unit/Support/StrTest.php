<?php

use DirectoryTree\ImapEngine\Enums\ImapFlag;
use DirectoryTree\ImapEngine\Support\Str;

test('set', function () {
    expect(Str::set(5, 10))->toBe('5:10');
    expect(Str::set('5', '10'))->toBe('5:10');
    expect(Str::set(5, INF))->toBe('5:*');
    expect(Str::set([5, 10]))->toBe('5,10');
    expect(Str::set(['5', '10']))->toBe('5,10');
    expect(Str::set([5]))->toBe('5');
    expect(Str::set(5))->toBe('5');
    expect(Str::set('*'))->toBe('*');
    expect(Str::set('$'))->toBe('$');
    expect(Str::set('4294967295'))->toBe('4294967295');
});

test('set rejects invalid sequence sets', function (array|int|string $from, int|float|string|null $to) {
    expect(fn () => Str::set($from, $to))->toThrow(InvalidArgumentException::class);
})->with([
    ['1'."\r\n".'TAG2 LOGOUT', null],
    [[1, '2'."\r\n".'TAG2 LOGOUT'], null],
    [[1, '2.0', 3], null],
    ['1 2', null],
    ['1,$', null],
    ['1::2', null],
    ['1:0', null],
    ['0', null],
    [0, null],
    [-1, null],
    ['4294967296', null],
    [1, '4294967296'],
    [[], null],
]);

test('set converts consecutive values into sequence ranges', function () {
    expect(Str::set([1, 2, 3, 5, 7, 8, 9]))->toBe('1:3,5,7:9');
    expect(Str::set([9, 8, 7, 5, 3, 2, 1]))->toBe('9:7,5,3:1');
    expect(Str::set(range(16902, 15146)))->toBe('16902:15146');
    expect(Str::set([1, 3, 5]))->toBe('1,3,5');
    expect(Str::set([1, 2, 3, 8, 7, 6]))->toBe('1:3,8:6');
    expect(Str::set(['1', '2', '3', '5']))->toBe('1:3,5');
    expect(Str::set([1, '*']))->toBe('1,*');
});

test('set preserves valid sequence set strings', function (string $value) {
    expect(Str::set($value))->toBe($value);
})->with(['1', '*', '1:*', '*:4', '9:3', '1,3:5,*']);

test('set validates inputs before and after formatting', function (mixed $from, mixed $to) {
    expect(fn () => Str::set($from, $to))->toThrow(InvalidArgumentException::class);
})->with([
    ["1\r\nX1 NOOP", null],
    [["1\r\nX1 NOOP"], null],
    [['1e2', 101], null],
    [['01', 2], null],
    [[], null],
    [1, "2\r\nX1 NOOP"],
    [1, 1.5],
]);

test('flags preserves system flags and keywords', function () {
    expect(Str::flags(['\\Seen', '\\Draft', '\\Custom', 'Important', '$Junk']))
        ->toBe('(\\Seen \\Draft \\Custom Important $Junk)');

    expect(Str::flags([]))->toBe('()');
});

test('flags validates each flag before formatting', function () {
    expect(fn () => Str::flags(['\\Seen', "Important\r\nX1 NOOP"]))
        ->toThrow(InvalidArgumentException::class);
});

test('parse sequence set expands values and ranges', function () {
    expect(Str::fromSequenceSet('1:3,7,10:8'))->toBe([1, 2, 3, 7, 10, 9, 8]);
});

test('credentials', function () {
    expect(Str::credentials('foo', 'bar'))->toBe('dXNlcj1mb28BYXV0aD1CZWFyZXIgYmFyAQE=');
});

test('set ignores $to when $from is a single-element array', function () {
    expect(Str::set([5], 10))->toBe('5');
});

test('set ignores $to when $from is a multi-element array', function () {
    expect(Str::set([5, 6], 10))->toBe('5:6');
});

test('escape removes newlines/control characters and escapes backslashes and double quotes', function () {
    // Newlines and control characters removed
    expect(Str::escape("Hello\nWorld"))->toBe('HelloWorld');
    expect(Str::escape("Hello\tWorld"))->toBe('HelloWorld'); // Tab (ASCII 9) removed

    // Double quotes are escaped
    expect(Str::escape('He said: "Hi"'))->toBe('He said: \\"Hi\\"');

    // Backslashes are escaped
    // Input: C:\Path\to\file becomes: C:\\Path\\to\\file (each '\' becomes '\\')
    expect(Str::escape('C:\Path\to\file'))->toBe('C:\\\\Path\\\\to\\\\file');
});

test('literal returns a double-quoted escaped string when no newline is present', function () {
    expect(Str::literal('hello'))->toBe('"hello"');
    expect(Str::literal('He said: "Hi"'))->toBe('"He said: \\"Hi\\""');
});

test('charset uses atoms when possible and quotes other names', function () {
    expect(Str::charset('UTF-8'))->toBe('UTF-8');
    expect(Str::charset('US-ASCII'))->toBe('US-ASCII');
    expect(Str::charset('UTF "8"'))->toBe('"UTF \\"8\\""');
});

test('charset rejects control characters', function (string $charset) {
    expect(fn () => Str::charset($charset))->toThrow(InvalidArgumentException::class);
})->with(["UTF\0-8", "UTF\t-8", "UTF\r-8", "UTF\n-8", "UTF\x7f-8"]);

test('atom accepts valid IMAP atoms', function (string $atom) {
    expect(Str::atom($atom))->toBe($atom);
})->with(['QRESYNC', 'UTF8=ACCEPT', 'X-GOOD-IDEA']);

test('atom rejects invalid IMAP atoms', function (string $atom) {
    expect(fn () => Str::atom($atom))->toThrow(InvalidArgumentException::class);
})->with(['', 'BAD CAPABILITY', "BAD\r\nCAPABILITY", 'BAD]CAPABILITY', 'BAD\\CAPABILITY']);

test('mechanism accepts valid SASL mechanism names', function (string $mechanism) {
    expect(Str::mechanism($mechanism))->toBe($mechanism);
})->with(['PLAIN', 'XOAUTH2', 'X-CUSTOM_MECHANISM']);

test('mechanism rejects invalid SASL mechanism names', function (string $mechanism) {
    expect(fn () => Str::mechanism($mechanism))->toThrow(InvalidArgumentException::class);
})->with(['', 'plain', 'BAD MECHANISM', "BAD\r\nMECHANISM", str_repeat('A', 21)]);

test('literal preserves strings that cannot be sent as quoted ASCII', function (string $input, int $length) {
    expect(Str::literal($input))->toBe(['{'.$length.'}', $input]);
})->with([
    ["hello\nworld", 11],
    ["hello\rworld", 11],
    ["hello\r\nworld", 12],
    ["hello\tworld", 11],
    ['café', 5],
]);

test('literal rejects NUL bytes', function () {
    expect(fn () => Str::literal("hello\0world"))->toThrow(InvalidArgumentException::class);
});

test('literal handles an array of literals', function () {
    expect(Str::literal(['first', 'second']))->toBe(['"first"', '"second"']);
});

test('list returns a properly formatted parenthesized list for a flat array', function () {
    expect(Str::list(['"a"', '"b"', '"c"']))->toBe('("a" "b" "c")');
});

test('list handles nested arrays recursively', function () {
    expect(Str::list(['"a"', ['"b"', '"c"']]))->toBe('("a" ("b" "c"))');
});

test('list returns empty parentheses for an empty array', function () {
    expect(Str::list([]))->toBe('()');
});

test('enums returns value for a single backed enum', function () {
    $result = Str::enums(ImapFlag::Seen);

    expect($result)->toBe('\Seen');
});

test('enums returns an array of enum values for an array of backed enums', function () {
    $result = Str::enums([ImapFlag::Seen, ImapFlag::Draft]);

    expect($result)->toBeArray();
    expect($result)->toEqual(['\Seen', '\Draft']);
});

test('enums returns the string when a string is provided', function () {
    $input = 'example string';

    $result = Str::enums($input);

    expect($result)->toBe($input);
});

test('enums handles nested arrays containing backed enums and strings', function () {
    $input = [
        [ImapFlag::Seen, 'nested string'],
        ImapFlag::Draft,
        'another string',
    ];

    $expected = [
        ['\Seen', 'nested string'],
        '\Draft',
        'another string',
    ];

    $result = Str::enums($input);

    expect($result)->toEqual($expected);
});

test('fromImapUtf7 decodes UTF-7 encoded folder names', function () {
    // Russian Cyrillic example from the bug report.
    $encoded = '&BBoEPgRABDcEOAQ9BDA-';
    $decoded = 'Корзина';

    expect(Str::fromImapUtf7($encoded))->toBe($decoded);
});

test('fromImapUtf7 handles non-encoded strings', function () {
    $plainString = 'INBOX';

    expect(Str::fromImapUtf7($plainString))->toBe($plainString);
});

test('fromImapUtf7 handles special characters', function () {
    // Ampersand is represented as &- in UTF-7.
    $encoded = '&-';
    $decoded = '&';

    expect(Str::fromImapUtf7($encoded))->toBe($decoded);
});

test('fromImapUtf7 handles mixed content', function () {
    // Test that the function doesn't modify the non-encoded part.
    $encoded = 'Hello &-';
    $decoded = 'Hello &';

    expect(Str::fromImapUtf7($encoded))->toBe($decoded);
});

test('fromImapUtf7 preserves existing UTF-8 characters', function () {
    // Test with various UTF-8 characters that should remain unchanged.
    $utf8String = 'Привет мир 你好 こんにちは ñáéíóú';

    // The function should return the string unchanged since it's already UTF-8.
    expect(Str::fromImapUtf7($utf8String))->toBe($utf8String);

    // Test with a mix of UTF-8 and regular ASCII.
    $mixedString = 'Hello Привет 123';
    expect(Str::fromImapUtf7($mixedString))->toBe($mixedString);
});

test('toImapUtf7 encodes plain ASCII as-is', function () {
    $input = 'Inbox';
    $expected = 'Inbox';

    expect(Str::toImapUtf7($input))->toBe($expected);
});

test('toImapUtf7 encodes ampersand correctly', function () {
    $input = 'Inbox & Archive';
    $expected = 'Inbox &- Archive';

    expect(Str::toImapUtf7($input))->toBe($expected);
});

test('toImapUtf7 encodes non-ASCII characters', function () {
    $input = 'Корзина'; // Russian for "Trash"
    $expected = '&BBoEPgRABDcEOAQ9BDA-';

    expect(Str::toImapUtf7($input))->toBe($expected);
});

test('toImapUtf7 encodes mixed content correctly', function () {
    $input = 'Work Корзина & Stuff';
    $expected = 'Work &BBoEPgRABDcEOAQ9BDA- &- Stuff';

    expect(Str::toImapUtf7($input))->toBe($expected);
});

test('sequence expansion preserves ascending descending and single value ranges', function () {
    expect(Str::fromSequenceSet('1:3,9:7,5:5,4294967294:4294967295'))
        ->toBe([1, 2, 3, 9, 8, 7, 5, 4294967294, 4294967295]);
});

test('sequence expansion handles large compact ranges', function () {
    $values = Str::fromSequenceSet('1:100000');

    expect($values)->toHaveCount(100000);
    expect($values[0])->toBe(1);
    expect($values[99999])->toBe(100000);
});
