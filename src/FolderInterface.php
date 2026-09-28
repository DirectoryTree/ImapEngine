<?php

namespace DirectoryTree\ImapEngine;

use DirectoryTree\ImapEngine\Idle\Events\EventInterface;
use DirectoryTree\ImapEngine\Selection\OptionInterface;
use DirectoryTree\ImapEngine\Selection\Result;

interface FolderInterface
{
    /**
     * Get the folder's mailbox.
     */
    public function mailbox(): MailboxInterface;

    /**
     * Get the folder path.
     */
    public function path(): string;

    /**
     * Get the folder attributes.
     *
     * @return string[]
     */
    public function attributes(): array;

    /**
     * Get the folder delimiter.
     */
    public function delimiter(): string;

    /**
     * Get the folder name.
     */
    public function name(): string;

    /**
     * Determine if the current folder is the same as the given.
     */
    public function is(FolderInterface $folder): bool;

    /**
     * Begin querying for messages.
     */
    public function messages(): MessageQueryInterface;

    /**
     * Watch mailbox events on a dedicated connection. Return false to stop.
     *
     * @param  callable(EventInterface): mixed  $callback
     */
    public function idle(callable $callback, callable|int $timeout = 300, OptionInterface ...$options): void;

    /**
     * Begin polling for new messages at the given frequency in seconds.
     */
    public function poll(callable $callback, ?callable $query = null, callable|int $frequency = 60): void;

    /**
     * Move or rename the current folder.
     */
    public function move(string $newPath): void;

    /**
     * Select the current folder.
     */
    public function select(bool $force = false, OptionInterface ...$options): Result;

    /**
     * Get the folder's quotas.
     *
     * @return array<array-key, array<string, array{usage: int, limit: int}>>
     */
    public function quota(): array;

    /**
     * Get the folder's status.
     *
     * @return array<string, string>
     */
    public function status(): array;

    /**
     * Examine the current folder and get detailed status information.
     *
     * @return array<int, list<string|array>>
     */
    public function examine(): array;

    /**
     * Expunge the mailbox and return the expunged message sequence numbers.
     *
     * @return array<int, string>
     */
    public function expunge(array|int|null $uids = null): array;

    /**
     * Delete the current folder.
     */
    public function delete(): void;
}
