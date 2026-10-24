<p align="center">
    <img src="https://github.com/DirectoryTree/ImapEngine/blob/master/art/logo.svg" width="300" alt="ImapEngine">
</p>

<p align="center">Manage IMAP mailboxes in PHP without the IMAP extension.</p>

<p align="center">
    <a href="https://github.com/DirectoryTree/ImapEngine/actions/workflows/run-tests.yml"><img src="https://img.shields.io/github/actions/workflow/status/DirectoryTree/ImapEngine/run-tests.yml?branch=master&amp;style=flat-square" alt="Tests"></a>
    <a href="https://packagist.org/packages/directorytree/imapengine"><img src="https://img.shields.io/packagist/dt/directorytree/imapengine.svg?style=flat-square" alt="Total Downloads"></a>
    <a href="https://packagist.org/packages/directorytree/imapengine"><img src="https://img.shields.io/packagist/v/directorytree/imapengine.svg?style=flat-square" alt="Latest Version"></a>
    <a href="https://github.com/DirectoryTree/ImapEngine/blob/master/license.md"><img src="https://img.shields.io/github/license/DirectoryTree/ImapEngine?style=flat-square" alt="License"></a>
</p>

<p align="center">
    <a href="https://imapengine.com/docs/installation">Installation</a>
    <span> · </span>
    <a href="https://imapengine.com">Documentation</a>
    <span> · </span>
    <a href="https://github.com/DirectoryTree/ImapEngine-Laravel">Laravel Integration</a>
</p>

### Partial body fetching

Fetch a byte range of a message section without downloading the whole section:

```php
$messages = $folder->messages()
    ->with(MessageData::text()->partial(0, 4096)->peek())
    ->get();

$preview = $messages->first()->data()->get('BODY[TEXT]<0>');

$chunk = $message->bodyPart('2', offset: 65536, length: 65536);
```

Offsets are zero-based and refer to transfer-encoded bytes. The server may return
fewer bytes at the end of a section, or an empty string beyond its end. A missing
message or section returns `null`. Partial data does not replace the complete body.

Attachments obtained through `attachments(fetch: true)` download in 64 KiB chunks
as their streams are read. Base64 and quoted-printable decoding continues across
chunk boundaries. Decoded content is cached in a temporary stream that spills to
disk beyond 2 MiB, allowing seeks and repeated reads without fetching again.

```php
$attachment = $message->attachments(fetch: true)[0];
$attachment->save('/path/to/attachment.pdf');
```

`save()` copies stream chunks directly to the destination. Calling `contents()` or
casting a stream to a string still allocates the requested contents in memory.
The decoded stream size is unknown (`null`) until the section has been fully read.

### Iterating over synchronization results

`FetchResult::messages()` and `StoreResult::messages()` return collections of
fetched message data. `FetchResult::vanished()` returns a `VanishedCollection`.
Result constructors accept collections rather than arrays.

`uids()`, `vanishedUids()`, and `modified()` return lazy collections. Iterate over
them directly to process identifiers without first building the complete arrays:

```php
foreach ($changes->vanished() as $vanished) {
    foreach ($vanished->uids() as $uid) {
        // Remove the message from your local mailbox.
    }
}

foreach ($store->modified() as $uid) {
    // Reconcile a message whose conditional flag update was rejected.
}
```

Call `->all()` when you need an array; this allocates memory for every returned
identifier. `vanishedUids()` combines groups and tracks previously yielded UIDs
to remove duplicates. Iterate over each group’s `uids()` for bounded-memory
processing of large ranges.

### Expunge results

`Folder::expunge()` returns an `ExpungeResult`. Read `sequenceNumbers()` for ordinary EXPUNGE responses or `vanishedUids()` for QRESYNC removals. These identify messages differently and are kept separate:

```php
$result = $folder->expunge([42, 43]);

$sequenceNumbers = $result->sequenceNumbers(); // Collection of sequence numbers
$vanishedUids = $result->vanishedUids(); // LazyCollection of UIDs
```

`vanished()` exposes the individual VANISHED groups, and `responses()` retains the raw server updates. Sequence numbers preserve server order and repeated positions because each removal shifts the messages that follow it.

### Read-only selection options

Both `$folder->examine(...$options)` and `$mailbox->examine($folder, ...$options)` accept `CondStore` and `QuickResync` selection options. They apply the same capability checks and QRESYNC enablement as `select()`.

Fetched data from sequence-number operations can omit the UID. Its flags and sequence number remain available, but `uid()` and `toMessage()` throw a `LogicException` until the data includes a UID.
