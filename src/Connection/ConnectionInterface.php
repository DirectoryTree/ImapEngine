<?php

namespace DirectoryTree\ImapEngine\Connection;

use DateTimeInterface;
use DirectoryTree\ImapEngine\AppendResult;
use DirectoryTree\ImapEngine\Collections\ResponseCollection;
use DirectoryTree\ImapEngine\Connection\Responses\Data\Data;
use DirectoryTree\ImapEngine\Connection\Responses\Response;
use DirectoryTree\ImapEngine\Connection\Responses\TaggedResponse;
use DirectoryTree\ImapEngine\Connection\Responses\UntaggedResponse;
use DirectoryTree\ImapEngine\Connection\Streams\StreamInterface;
use DirectoryTree\ImapEngine\Connection\Tokens\Token;
use DirectoryTree\ImapEngine\Enums\ImapIdentifier;
use DirectoryTree\ImapEngine\Fetch\ModifierInterface as FetchModifierInterface;
use DirectoryTree\ImapEngine\FetchResult;
use DirectoryTree\ImapEngine\ImapSort;
use DirectoryTree\ImapEngine\Selection\OptionInterface;
use DirectoryTree\ImapEngine\Selection\Result as SelectionResult;
use DirectoryTree\ImapEngine\Store\ModifierInterface as StoreModifierInterface;
use DirectoryTree\ImapEngine\StoreResult;
use Generator;
use SensitiveParameter;

interface ConnectionInterface
{
    /**
     * Open a new connection.
     *
     * @see https://datatracker.ietf.org/doc/html/rfc9051#name-state-and-flow-diagram
     */
    public function connect(string $host, ?int $port = null, #[SensitiveParameter] array $options = []): void;

    /**
     * Close the current connection.
     */
    public function disconnect(): void;

    /**
     * Determine if the current session is connected.
     */
    public function connected(): bool;

    /**
     * Read and parse the next reply from the stream.
     */
    public function read(): Data|Token|Response|null;

    /**
     * Write a protocol line with CRLF, optionally redacting it from logs.
     *
     * This bypasses command tagging and the active IDLE guard.
     */
    public function write(string $data, bool $sensitive = false): void;

    /**
     * Get the underlying stream for low-level transport access.
     *
     * Direct IO bypasses parsing, logging, and connection state management.
     */
    public function stream(): StreamInterface;

    /**
     * Send a "LOGIN" command.
     *
     * Login to a new session.
     *
     * @see https://datatracker.ietf.org/doc/html/rfc9051#name-login-command
     */
    public function login(string $user, #[SensitiveParameter] string $password): TaggedResponse;

    /**
     * Send a "LOGOUT" command.
     *
     * Logout of the current server session.
     *
     * @see https://datatracker.ietf.org/doc/html/rfc9051#name-logout-command
     */
    public function logout(): void;

    /**
     * Send an "AUTHENTICATE" command.
     *
     * Authenticate using a SASL mechanism. Initial data requires SASL-IR support.
     * Yields decoded challenges and accepts replies through Generator::send().
     * Sending null cancels the exchange.
     *
     * @return Generator<int, string, ?string, TaggedResponse>
     *
     * @see https://datatracker.ietf.org/doc/html/rfc4959
     * @see https://datatracker.ietf.org/doc/html/rfc9051#name-authenticate-command
     */
    public function authenticate(string $mechanism, ?string $initial = null): Generator;

    /**
     * Send a "STARTTLS" command.
     *
     * Upgrade the current plaintext connection to a secure TLS-encrypted connection.
     *
     * @see https://datatracker.ietf.org/doc/html/rfc9051#name-starttls-command
     */
    public function startTls(): void;

    /**
     * Send an "IDLE" command and return the session managing its responses.
     *
     * @see https://datatracker.ietf.org/doc/html/rfc9051#name-idle-command
     */
    public function idle(): IdleSession;

    /**
     * Send a "NOOP" command.
     *
     * @see https://datatracker.ietf.org/doc/html/rfc9051#name-noop-command
     */
    public function noop(): TaggedResponse;

    /**
     * Send an "ENABLE" command.
     *
     * @see https://datatracker.ietf.org/doc/html/rfc5161
     */
    public function enable(string ...$capabilities): ResponseCollection;

    /**
     * Send an "EXPUNGE" or "UID EXPUNGE" command.
     *
     * Permanently remove deleted messages, optionally restricted to the given UIDs.
     *
     * @return ResponseCollection<array-key, UntaggedResponse>
     *
     * @see https://datatracker.ietf.org/doc/html/rfc9051#name-expunge-command
     */
    public function expunge(array|int|string|null $uids = null): ResponseCollection;

    /**
     * Send a "CAPABILITY" command.
     *
     * Get the mailbox's available capabilities.
     *
     * @see https://datatracker.ietf.org/doc/html/rfc9051#name-capability-command
     */
    public function capability(): UntaggedResponse;

    /**
     * Send a "SEARCH" command.
     *
     * Execute a search request, returning UIDs by default.
     * The charset is omitted by default and must remain omitted after enabling UTF8=ACCEPT.
     *
     * @param  array<string|array{string, string}|ImapCommandArgument>  $params  Command arguments, including a CHARSET clause when needed.
     *
     * @see https://datatracker.ietf.org/doc/html/rfc9051#name-search-command
     */
    public function search(array $criteria, ?string $charset = null, ImapIdentifier $identifier = ImapIdentifier::Uid): UntaggedResponse;

    /**
     * Send a "SORT" command.
     *
     * Execute a sort request using RFC 5256, returning UIDs by default.
     *
     * @param  array<string|array{string, string}|ImapCommandArgument>  $params
     *
     * @see https://datatracker.ietf.org/doc/html/rfc5256
     */
    public function sort(ImapSort $sort, array $criteria, string $charset = 'UTF-8', ImapIdentifier $identifier = ImapIdentifier::Uid): UntaggedResponse;

    /**
     * Send an "ID" command.
     *
     * Exchange identification information.
     *
     * @param  array<string, string|null>|null  $parameters
     *
     * @see https://datatracker.ietf.org/doc/html/rfc2971.
     */
    public function id(?array $parameters = null): UntaggedResponse;

    /**
     * Send a "FETCH" command.
     *
     * Fetch one or more items or an ALL, FAST, or FULL macro.
     * Message sets accept an ID, an array of IDs, or a sequence string such as '1:*'.
     *
     * @return ResponseCollection<array-key, UntaggedResponse>
     *
     * @see https://datatracker.ietf.org/doc/html/rfc9051#name-fetch-command
     * @see https://datatracker.ietf.org/doc/html/rfc7162#section-3.1.4
     */
    public function fetch(array|int|string $set, array|string $items, ImapIdentifier $identifier = ImapIdentifier::Uid, FetchModifierInterface ...$modifiers): FetchResult;

    /**
     * Send an IMAP command.
     *
     * @param  array<string|array{string, string}|ImapCommandArgument>  $tokens
     */
    public function send(string $name, #[SensitiveParameter] array $tokens = [], ?string &$tag = null): void;

    /**
     * Send a "SELECT" command.
     *
     * Select the specified folder.
     *
     * @return ResponseCollection<array-key, UntaggedResponse>
     *
     * @see https://datatracker.ietf.org/doc/html/rfc9051#name-select-command
     */
    public function select(string $folder = 'INBOX', OptionInterface ...$options): SelectionResult;

    /**
     * Send a "EXAMINE" command.
     *
     * Examine a given folder.
     *
     * @return ResponseCollection<array-key, UntaggedResponse>
     *
     * @see https://datatracker.ietf.org/doc/html/rfc9051#name-examine-command
     */
    public function examine(string $folder = 'INBOX', OptionInterface ...$options): SelectionResult;

    /**
     * Send a "LIST" command.
     *
     * Get folders and any additional responses requested by return options.
     * Selection options and multiple patterns require LIST-EXTENDED support.
     *
     * @return ResponseCollection<array-key, UntaggedResponse>
     *
     * @see https://datatracker.ietf.org/doc/html/rfc5258
     * @see https://datatracker.ietf.org/doc/html/rfc5819
     * @see https://datatracker.ietf.org/doc/html/rfc9051#name-list-command
     */
    public function list(string $reference = '', array|string $pattern = '*', array $selection = [], array $return = []): ResponseCollection;

    /**
     * Send a "STATUS" command.
     *
     * Get the status of a given folder.
     *
     * @see https://datatracker.ietf.org/doc/html/rfc9051#name-status-command
     */
    public function status(string $folder = 'INBOX', array $items = ['MESSAGES', 'UNSEEN', 'UIDNEXT', 'UIDVALIDITY']): UntaggedResponse;

    /**
     * Send a "STORE" command.
     *
     * Add, remove, or replace message flags using '+', '-', or null as the mode.
     *
     * @return ResponseCollection<array-key, UntaggedResponse>
     *
     * @see https://datatracker.ietf.org/doc/html/rfc9051#name-store-command
     * @see https://datatracker.ietf.org/doc/html/rfc7162#section-3.1.3
     */
    public function store(array|int|string $set, array|string $flags, ?string $mode = '+', bool $silent = true, ImapIdentifier $identifier = ImapIdentifier::Uid, StoreModifierInterface ...$modifiers): StoreResult;

    /**
     * Send a "APPEND" command.
     *
     * Append a new message to given folder.
     *
     * @see https://datatracker.ietf.org/doc/html/rfc9051#name-append-command
     */
    public function append(string $folder, string $message, ?array $flags = null, ?DateTimeInterface $date = null): AppendResult;

    /**
     * Send a "COPY" or "UID COPY" command.
     *
     * Copy message set from current folder to other folder.
     *
     * @see https://datatracker.ietf.org/doc/html/rfc9051#name-copy-command
     */
    public function copy(array|int|string $set, string $folder, ImapIdentifier $identifier = ImapIdentifier::Uid): TaggedResponse;

    /**
     * Send a "MOVE" or "UID MOVE" command.
     *
     * Move a message set from current folder to another folder.
     *
     * @see https://datatracker.ietf.org/doc/html/rfc9051#name-move-command
     */
    public function move(array|int|string $set, string $folder, ImapIdentifier $identifier = ImapIdentifier::Uid): TaggedResponse;

    /**
     * Send a "CREATE" command.
     *
     * Create a new folder.
     *
     * @return ResponseCollection<array-key, UntaggedResponse>
     *
     * @see https://datatracker.ietf.org/doc/html/rfc9051#name-create-command
     */
    public function create(string $folder): ResponseCollection;

    /**
     * Send a "DELETE" command.
     *
     * Delete a folder.
     *
     * @see https://datatracker.ietf.org/doc/html/rfc9051#name-delete-command
     */
    public function delete(string $folder): TaggedResponse;

    /**
     * Send a "RENAME" command.
     *
     * Rename an existing folder.
     *
     * @see https://datatracker.ietf.org/doc/html/rfc9051#name-rename-command
     */
    public function rename(string $oldPath, string $newPath): TaggedResponse;

    /**
     * Send a "SUBSCRIBE" command.
     *
     * Subscribe to a folder.
     *
     * @see https://datatracker.ietf.org/doc/html/rfc9051#name-subscribe-command
     */
    public function subscribe(string $folder): TaggedResponse;

    /**
     * Send a "UNSUBSCRIBE" command.
     *
     * Unsubscribe from a folder.
     *
     * @see https://datatracker.ietf.org/doc/html/rfc9051#name-unsubscribe-command
     */
    public function unsubscribe(string $folder): TaggedResponse;

    /**
     * Send a "GETQUOTA" command.
     *
     * Retrieve quota information about a specific quota root.
     *
     * @see https://datatracker.ietf.org/doc/html/rfc9208#name-getquota
     */
    public function getQuota(string $root): UntaggedResponse;

    /**
     * Send a "GETQUOTAROOT" command.
     *
     * Retrieve quota root information about a mailbox.
     *
     * @return ResponseCollection<array-key, UntaggedResponse>
     *
     * @see https://datatracker.ietf.org/doc/html/rfc9208#name-getquotaroot
     */
    public function getQuotaRoot(string $mailbox): ResponseCollection;
}
