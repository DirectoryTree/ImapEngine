<?php

use DirectoryTree\ImapEngine\Collections\VanishedCollection;
use DirectoryTree\ImapEngine\FetchResult;
use DirectoryTree\ImapEngine\Vanished;
use Illuminate\Support\LazyCollection;

test('vanished uids remain lazy across groups and preserve unique encounter order', function () {
    $result = new FetchResult(vanished: new VanishedCollection([
        new Vanished('3,1,3'),
        new Vanished('1:4294967295'),
    ]));

    $uids = $result->vanishedUids();

    expect($uids)->toBeInstanceOf(LazyCollection::class);
    expect($uids->take(5)->all())->toBe([3, 1, 2, 4, 5]);
    expect($uids->take(5)->all())->toBe([3, 1, 2, 4, 5]);

    $filtered = $result->vanished()->forMessageSet('1:3,4294967295');

    expect($filtered->uids()->all())->toBe([3, 1, 2, 4294967295]);
});

test('vanished uids preserve the original groups and the order of overlapping ranges', function (): void {
    $result = new FetchResult(vanished: new VanishedCollection([
        new Vanished('7:4', earlier: true),
        new Vanished('5:9,4294967295'),
    ]));

    $uids = $result->vanishedUids();
    $result->vanished()->push(new Vanished('4294967295,3'));

    expect($uids->all())->toBe([7, 6, 5, 4, 8, 9, 4294967295]);
    expect($result->vanishedUids()->all())->toBe([7, 6, 5, 4, 8, 9, 4294967295, 3]);
});
