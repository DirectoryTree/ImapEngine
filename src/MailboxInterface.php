<?php

namespace DirectoryTree\ImapEngine;

use DirectoryTree\Imap\Capabilities;
use DirectoryTree\Imap\Collections\ResponseCollection;
use DirectoryTree\Imap\Connection\ConnectionInterface;
use DirectoryTree\Imap\Selection\OptionInterface;
use DirectoryTree\Imap\SelectionResult;
use SensitiveParameter;

interface MailboxInterface
{
    /**
     * Get mailbox configuration values.
     */
    public function config(?string $key = null, mixed $default = null): mixed;

    /**
     * Get a stable identifier for this mailbox account.
     */
    public function fingerprint(): string;

    /**
     * Get the mailbox connection.
     */
    public function connection(): ConnectionInterface;

    /**
     * Determine if connection was established.
     */
    public function connected(): bool;

    /**
     * Reconnect to the same account, optionally replacing the stored password or token.
     *
     * A null password retains the current credentials. A replacement is retained
     * for subsequent connections, even if authentication fails.
     */
    public function reconnect(#[SensitiveParameter] ?string $password = null): void;

    /**
     * Connect to the server.
     */
    public function connect(?ConnectionInterface $connection = null): void;

    /**
     * Disconnect from server.
     */
    public function disconnect(): void;

    /**
     * Get the inbox without connecting. Its attributes and delimiter are loaded on demand.
     */
    public function inbox(): FolderInterface;

    /**
     * Begin querying for mailbox folders.
     */
    public function folders(): FolderRepositoryInterface;

    /**
     * Get the mailbox's capabilities.
     */
    public function capabilities(): Capabilities;

    /**
     * Enable the given mailbox capabilities for the current connection.
     *
     * Call this before selecting or examining any folder.
     */
    public function enable(string ...$capabilities): ResponseCollection;

    /**
     * Select the given folder.
     */
    public function select(FolderInterface $folder, bool $force = false, OptionInterface ...$options): SelectionResult;

    /**
     * Examine the given folder, invalidating the cached writable selection.
     */
    public function examine(FolderInterface $folder, OptionInterface ...$options): SelectionResult;

    /**
     * Determine if the given folder is selected.
     */
    public function selected(FolderInterface $folder): bool;
}
