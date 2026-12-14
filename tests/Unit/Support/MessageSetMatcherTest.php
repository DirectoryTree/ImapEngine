<?php

use DirectoryTree\ImapEngine\Support\MessageSetMatcher;

test('it matches individual numbers and ranges', function (int $number, bool $matches) {
    $matcher = new MessageSetMatcher('2,10:5,18:20');

    expect($matcher->contains($number))->toBe($matches);
})->with([
    [2, true],
    [5, true],
    [7, true],
    [10, true],
    [18, true],
    [20, true],
    [1, false],
    [4, false],
    [11, false],
    [21, false],
]);

test('it matches unordered overlapping and adjacent ranges', function (int $number, bool $matches) {
    $matcher = new MessageSetMatcher('20:18,1:4,10:5,3:8,17:15');

    expect($matcher->contains($number))->toBe($matches);
})->with([
    [1, true],
    [10, true],
    [15, true],
    [20, true],
    [11, false],
    [14, false],
    [21, false],
]);

test('it matches sets containing many compact ranges', function () {
    $ranges = [];

    for ($number = 1; $number <= 10000; $number += 4) {
        $ranges[] = $number.':'.($number + 1);
    }

    $matcher = new MessageSetMatcher(implode(',', $ranges));

    expect($matcher->contains(1))->toBeTrue();
    expect($matcher->contains(5001))->toBeTrue();
    expect($matcher->contains(9999))->toBeFalse();
    expect($matcher->contains(10001))->toBeFalse();

    $reversed = implode(',', array_reverse($ranges));

    expect($matcher->intersect($reversed))->toBe($reversed);
});

test('it intersects sparse message numbers in server order', function (): void {
    $numbers = range(1, 7999, 2);
    $matcher = new MessageSetMatcher(implode(',', $numbers));

    $vanished = implode(',', range(8000, 1));

    expect($matcher->intersect($vanished))->toBe(implode(',', array_reverse($numbers)));
});

test('it preserves server-resolved sets without guessing their bounds', function (string $set) {
    $matcher = new MessageSetMatcher($set);

    expect($matcher->contains(1))->toBeTrue();
    expect($matcher->contains(4294967295))->toBeTrue();
})->with(['*', '999:*', '*:999', '$']);

test('it intersects compact ranges without expanding them', function (string $requested, string $vanished, string $expected) {
    expect((new MessageSetMatcher($requested))->intersect($vanished))->toBe($expected);
})->with([
    ['4294967295', '1:4294967294', ''],
    ['4294967294:4294967295', '1:4294967295', '4294967294:4294967295'],
    ['3:5,4:8,7,10', '12:1', '10,8:3'],
    ['2,4:6', '1:5,6:3', '2,4:5,6:4'],
    ['3:5,9:11,15', '15,7,11:5,9,3:2,15', '15,11:9,5,9,3,15'],
    ['3:5,9:11', '1:2,6:8,12:14', ''],
    ['*', '1:4294967295', '1:4294967295'],
    ['99:*', '4:1', '4:1'],
    ['$', '4:1', '4:1'],
]);
