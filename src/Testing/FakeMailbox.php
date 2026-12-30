<?php

namespace DirectoryTree\ImapEngine\Testing;

use DirectoryTree\Imap\Capabilities;
use DirectoryTree\Imap\Collections\ResponseCollection;
use DirectoryTree\Imap\Connection\ConnectionInterface;
use DirectoryTree\Imap\Exceptions\Exception;
use DirectoryTree\Imap\Exceptions\ImapCapabilityException;
use DirectoryTree\Imap\Selection\OptionInterface;
use DirectoryTree\Imap\Selection\RequiresEnablementInterface;
use DirectoryTree\Imap\SelectionResult;
use DirectoryTree\Imap\UsesSequenceNumbersInterface;
use DirectoryTree\ImapEngine\Collections\FolderCollection;
use DirectoryTree\ImapEngine\FolderInterface;
use DirectoryTree\ImapEngine\FolderRepositoryInterface;
use DirectoryTree\ImapEngine\HasMailboxFingerprint;
use DirectoryTree\ImapEngine\MailboxInterface;
use InvalidArgumentException;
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

        $this->capabilities = Capabilities::from(...$this->capabilities->advertised());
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
            Capabilities::from(...$capabilities),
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
        $requested = $current->toEnable(...$capabilities);

        if (empty($requested)) {
            return new ResponseCollection;
        }

        if ($this->selected || $this->examined) {
            throw new ImapCapabilityException(
                'Unable to enable capabilities while a folder is selected or examined. Reconnect before enabling them.'
            );
        }

        $this->capabilities = $current->withEnabled(...$requested);

        return new ResponseCollection;
    }

    /**
     * {@inheritDoc}
     */
    public function select(FolderInterface $folder, bool $force = false, OptionInterface ...$options): SelectionResult
    {
        $this->prepareSelectionOptions($options);

        $this->examined = null;
        $this->selected = $folder;

        return new SelectionResult;
    }

    /**
     * Validate and enable extensions required by selection options.
     *
     * @param  OptionInterface[]  $options
     */
    protected function prepareSelectionOptions(array $options): void
    {
        foreach ($options as $option) {
            $this->capabilities()->require($option->capability());

            if ($option instanceof RequiresEnablementInterface) {
                $this->enable($option->capability());
            }

            if ($option instanceof UsesSequenceNumbersInterface
                && $this->capabilities->isEnabled('UIDONLY')
                && $option->usesSequenceNumbers()) {
                throw new InvalidArgumentException('Message sequence numbers cannot be used after enabling UIDONLY.');
            }
        }
    }

    /**
     * {@inheritDoc}
     */
    public function examine(FolderInterface $folder, OptionInterface ...$options): SelectionResult
    {
        $this->prepareSelectionOptions($options);

        $this->selected = null;
        $this->examined = $folder;

        return new SelectionResult;
    }

    /**
     * {@inheritDoc}
     */
    public function selected(FolderInterface $folder): bool
    {
        return $this->selected?->is($folder) ?? false;
    }
}
