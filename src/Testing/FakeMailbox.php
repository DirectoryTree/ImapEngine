<?php

namespace DirectoryTree\ImapEngine\Testing;

use DirectoryTree\ImapEngine\Capabilities;
use DirectoryTree\ImapEngine\Capability;
use DirectoryTree\ImapEngine\Collections\FolderCollection;
use DirectoryTree\ImapEngine\Collections\ResponseCollection;
use DirectoryTree\ImapEngine\Connection\ConnectionInterface;
use DirectoryTree\ImapEngine\Exceptions\Exception;
use DirectoryTree\ImapEngine\Exceptions\ImapCapabilityException;
use DirectoryTree\ImapEngine\FolderInterface;
use DirectoryTree\ImapEngine\FolderRepositoryInterface;
use DirectoryTree\ImapEngine\HasMailboxFingerprint;
use DirectoryTree\ImapEngine\MailboxInterface;
use DirectoryTree\ImapEngine\Selection\OptionInterface;
use DirectoryTree\ImapEngine\Selection\RequiresEnablementInterface;
use DirectoryTree\ImapEngine\Selection\Result;
use SensitiveParameter;

class FakeMailbox implements MailboxInterface
{
    use HasMailboxFingerprint;

    /**
     * The currently selected folder.
     */
    protected ?FolderInterface $selected = null;

    /**
     * The currently examined folder.
     */
    protected ?FolderInterface $examined = null;

    /**
     * Constructor.
     */
    protected function __construct(
        protected array $config,
        protected FolderCollection $folders,
        protected Capabilities $capabilities,
    ) {
        /** @var FakeFolder $folder */
        foreach ($folders as $folder) {
            $folder->setMailbox($this);
        }
    }

    /**
     * Prepare the cloned instance.
     */
    public function __clone(): void
    {
        $this->folders = $this->folders->map(
            fn (FakeFolder $folder) => (clone $folder)->setMailbox($this)
        );

        $this->reset();
    }

    /**
     * Reset the connection state.
     */
    protected function reset(): void
    {
        $this->selected = null;
        $this->examined = null;

        $this->capabilities = Capabilities::from(
            ...array_map(
                fn (string $capability) => Capability::make($capability),
                $this->capabilities->all()
            )
        );
    }

    /**
     * Make a new fake mailbox.
     *
     * @param  FakeFolder[]  $folders
     * @param  string[]  $capabilities
     */
    public static function make(array $config = [], array $folders = [], array $capabilities = []): static
    {
        return new static(
            $config,
            new FolderCollection($folders),
            Capabilities::from(
                ...array_map(fn (string $capability) => Capability::make($capability), $capabilities)
            ),
        );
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
        throw new Exception('Unsupported.');
    }

    /**
     * {@inheritDoc}
     */
    public function connected(): bool
    {
        return true;
    }

    /**
     * {@inheritDoc}
     */
    public function reconnect(#[SensitiveParameter] ?string $password = null): void
    {
        if ($password !== null) {
            $this->config['password'] = $password;
        }

        $this->reset();
    }

    /**
     * {@inheritDoc}
     */
    public function connect(?ConnectionInterface $connection = null): void
    {
        // Do nothing.
    }

    /**
     * {@inheritDoc}
     */
    public function disconnect(): void
    {
        $this->reset();
    }

    /**
     * {@inheritDoc}
     */
    public function inbox(): FolderInterface
    {
        return $this->folders()->findOrFail('inbox');
    }

    /**
     * {@inheritDoc}
     */
    public function folders(): FolderRepositoryInterface
    {
        return new FakeFolderRepository($this, $this->folders);
    }

    /**
     * {@inheritDoc}
     */
    public function capabilities(): Capabilities
    {
        return $this->capabilities;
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

        if ($this->selected || $this->examined) {
            throw new ImapCapabilityException(
                'Unable to enable capabilities while a folder is selected or examined. Reconnect before enabling them.'
            );
        }

        $items = $current->items();

        foreach ($requested as $capability) {
            $items[$capability] = Capability::make($capability, enabled: true);
        }

        $this->capabilities = Capabilities::from(...array_values($items));

        return new ResponseCollection;
    }

    /**
     * {@inheritDoc}
     */
    public function select(FolderInterface $folder, bool $force = false, OptionInterface ...$options): Result
    {
        $this->prepareSelectionOptions($options);

        $this->examined = null;
        $this->selected = $folder;

        return new Result;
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
            }
        }
    }

    /**
     * {@inheritDoc}
     */
    public function examine(FolderInterface $folder, OptionInterface ...$options): Result
    {
        $this->prepareSelectionOptions($options);

        $this->selected = null;
        $this->examined = $folder;

        return new Result;
    }

    /**
     * {@inheritDoc}
     */
    public function selected(FolderInterface $folder): bool
    {
        return $this->selected?->is($folder) ?? false;
    }
}
