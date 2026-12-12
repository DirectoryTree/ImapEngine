<?php

namespace DirectoryTree\ImapEngine;

use DirectoryTree\ImapEngine\Collections\ResponseCollection;
use DirectoryTree\ImapEngine\Connection\ConnectionInterface;
use DirectoryTree\ImapEngine\Connection\ImapConnection;
use DirectoryTree\ImapEngine\Connection\Loggers\EchoLogger;
use DirectoryTree\ImapEngine\Connection\Loggers\FileLogger;
use DirectoryTree\ImapEngine\Connection\Streams\ImapStream;
use DirectoryTree\ImapEngine\Connection\Tokens\Token;
use DirectoryTree\ImapEngine\Exceptions\ImapCapabilityException;
use DirectoryTree\ImapEngine\Selection\OptionInterface;
use DirectoryTree\ImapEngine\Selection\RequiresEnablementInterface;
use DirectoryTree\ImapEngine\Selection\Result;
use Exception;
use InvalidArgumentException;
use SensitiveParameter;
use Throwable;

class Mailbox implements MailboxInterface
{
    use HasMailboxFingerprint;

    /**
     * The mailbox configuration.
     */
    protected array $config = [
        'port' => 993,
        'host' => '',
        'timeout' => 30,
        'debug' => false,
        'username' => '',
        'password' => '',
        'encryption' => 'ssl',
        'validate_cert' => true,
        'authentication' => 'login',
        'tls' => [],
        'proxy' => [
            'socket' => null,
            'username' => null,
            'password' => null,
            'request_fulluri' => false,
        ],
    ];

    /**
     * The result from the currently selected folder.
     */
    protected ?Result $selection = null;

    /**
     * The currently selected or examined folder.
     */
    protected ?FolderInterface $folder = null;

    /**
     * The cached mailbox capabilities.
     *
     * @see https://datatracker.ietf.org/doc/html/rfc9051#section-6.1.1
     */
    protected ?Capabilities $capabilities = null;

    /**
     * The mailbox connection.
     */
    protected ?ConnectionInterface $connection = null;

    /**
     * Constructor.
     */
    public function __construct(array $config = [])
    {
        $this->config = array_merge($this->config, $config);
    }

    /**
     * Prepare the cloned instance.
     */
    public function __clone(): void
    {
        $this->reset();
    }

    /**
     * Reset the connection state.
     */
    protected function reset(): void
    {
        $this->folder = null;
        $this->selection = null;
        $this->connection = null;
        $this->capabilities = null;
    }

    /**
     * Exclude the active connection from the serialized mailbox.
     */
    public function __serialize(): array
    {
        return ['config' => $this->config];
    }

    /**
     * Restore the mailbox configuration for a new connection.
     */
    public function __unserialize(array $data): void
    {
        $this->config = $data['config'];
    }

    /**
     * Make a new mailbox instance.
     */
    public static function make(array $config = []): static
    {
        return new static($config);
    }

    /**
     * {@inheritDoc}
     */
    public function config(?string $key = null, mixed $default = null): mixed
    {
        return data_get($this->config, $key, $default);
    }

    /**
     * {@inheritDoc}
     */
    public function connection(): ConnectionInterface
    {
        if (! $this->connection) {
            $this->connect();
        }

        return $this->connection;
    }

    /**
     * {@inheritDoc}
     */
    public function connected(): bool
    {
        return (bool) $this->connection?->connected();
    }

    /**
     * {@inheritDoc}
     */
    public function reconnect(#[SensitiveParameter] ?string $password = null): void
    {
        $this->disconnect();

        if (! is_null($password)) {
            $this->config['password'] = $password;
        }

        $this->connect();
    }

    /**
     * {@inheritDoc}
     */
    public function connect(?ConnectionInterface $connection = null): void
    {
        if ($this->connected()) {
            return;
        }

        $debug = $this->config('debug');

        $this->connection = $connection ?? new ImapConnection(new ImapStream, match (true) {
            class_exists($debug) => new $debug,
            is_string($debug) => new FileLogger($debug),
            is_bool($debug) && $debug => new EchoLogger,
            default => null,
        });

        try {
            $this->connection->connect($this->config('host'), $this->config('port'), [
                'tls' => $this->config('tls'),
                'proxy' => $this->config('proxy'),
                'debug' => $this->config('debug'),
                'timeout' => $this->config('timeout'),
                'encryption' => $this->config('encryption'),
                'validate_cert' => $this->config('validate_cert'),
            ]);

            $this->authenticate();
        } catch (Throwable $e) {
            $this->connection->disconnect();
            $this->reset();

            throw $e;
        }
    }

    /**
     * Authenticate the current session.
     */
    protected function authenticate(): void
    {
        $username = $this->config('username');
        $password = $this->config('password');

        match ($this->config('authentication')) {
            'login' => $this->connection->login($username, $password),
            'external' => (new Authentication(
                $this->connection,
                new Authentication\External($username),
            ))->authenticate(),
            'xoauth2' => (new Authentication(
                $this->connection,
                new Authentication\XOAuth2($username, $password),
            ))->authenticate(),
            default => throw new InvalidArgumentException(
                'Unsupported authentication mechanism.'
            ),
        };
    }

    /**
     * {@inheritDoc}
     */
    public function disconnect(): void
    {
        try {
            $this->connection?->logout();
            $this->connection?->disconnect();
        } catch (Exception) {
            // Do nothing.
        } finally {
            $this->reset();
        }
    }

    /**
     * {@inheritDoc}
     */
    public function inbox(): FolderInterface
    {
        // "INBOX" is a special name reserved for the user's primary mailbox.
        // See: https://datatracker.ietf.org/doc/html/rfc9051#section-5.1
        return $this->folders()->find('INBOX');
    }

    /**
     * {@inheritDoc}
     */
    public function folders(): FolderRepositoryInterface
    {
        // Ensure the connection is established.
        $this->connection();

        return new FolderRepository($this);
    }

    /**
     * {@inheritDoc}
     */
    public function capabilities(): Capabilities
    {
        return $this->capabilities ??= Capabilities::from(
            ...array_map(
                fn (Token $token) => Capability::make($token->value),
                $this->connection()->capability()->tokensAfter(2)
            )
        );
    }

    /**
     * {@inheritDoc}
     */
    public function enable(string ...$capabilities): ResponseCollection
    {
        $current = $this->capabilities();

        $requested = Capabilities::from(
            ...array_map(fn (string $capability) => Capability::make($capability), $capabilities)
        );

        foreach ($requested->all() as $capability) {
            if (! $current->has($capability)) {
                throw new ImapCapabilityException(
                    "Unable to enable capability [$capability]. IMAP server does not support it."
                );
            }
        }

        $requested = array_values(array_filter(
            $requested->all(),
            fn (string $capability) => ! $current->enabled($capability),
        ));

        if (empty($requested)) {
            return new ResponseCollection;
        }

        if ($this->folder) {
            throw new ImapCapabilityException(
                'Unable to enable capabilities while a folder is selected or examined. Reconnect before enabling them.'
            );
        }

        $responses = $this->connection()->enable(...$requested);

        $items = $current->items();

        foreach ($responses as $response) {
            if (! $response->type()->is('ENABLED')) {
                continue;
            }

            foreach ($response->tokensAfter(2) as $token) {
                $capability = Capability::make($token->value, enabled: true);

                if ($current->has($capability->name())) {
                    $items[$capability->name()] = $capability;
                }
            }
        }

        $this->capabilities = Capabilities::from(...array_values($items));

        return $responses;
    }

    /**
     * {@inheritDoc}
     */
    public function select(FolderInterface $folder, bool $force = false, OptionInterface ...$options): Result
    {
        $this->prepareSelectionOptions($options);

        if (! $this->selected($folder) || $force || $options) {
            $this->folder = null;
            $this->selection = null;

            $selection = $this->connection()->select($folder->path(), ...$options);

            $this->folder = $folder;
            $this->selection = $selection;
        }

        return $this->selection;
    }

    /**
     * Validate and enable extensions required by selection options.
     *
     * @param  OptionInterface[]  $options
     */
    protected function prepareSelectionOptions(array $options): void
    {
        foreach ($options as $option) {
            if (! $this->capabilities()->supports($option->capability())) {
                throw new ImapCapabilityException(
                    "Unable to select folder with [{$option->capability()}]. IMAP server does not support it."
                );
            }

            if ($option instanceof RequiresEnablementInterface) {
                $this->enable($option->capability());

                if (! $this->capabilities()->enabled($option->capability())) {
                    throw new ImapCapabilityException(
                        "Unable to select folder with [{$option->capability()}]. IMAP server did not enable it."
                    );
                }
            }
        }
    }

    /**
     * {@inheritDoc}
     */
    public function examine(FolderInterface $folder, OptionInterface ...$options): Result
    {
        $this->prepareSelectionOptions($options);

        // EXAMINE replaces the server selection with a read-only one, even
        // for the same folder. The next query must select it again.
        $this->folder = null;
        $this->selection = null;

        $selection = $this->connection()->examine($folder->path(), ...$options);

        $this->folder = $folder;

        return $selection;
    }

    /**
     * {@inheritDoc}
     */
    public function selected(FolderInterface $folder): bool
    {
        return $this->selection && $this->folder?->is($folder);
    }
}
