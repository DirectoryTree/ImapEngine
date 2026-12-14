<?php

namespace DirectoryTree\ImapEngine;

use DirectoryTree\ImapEngine\Exceptions\ImapCapabilityException;

readonly class Capabilities
{
    /**
     * The capabilities fully incorporated into IMAP4rev2.
     *
     * @see https://www.rfc-editor.org/rfc/rfc9051#appendix-E
     */
    protected const IMAP4REV2_CAPABILITIES = [
        'IDLE',
        'MOVE',
        'ENABLE',
        'ESEARCH',
        'SASL-IR',
        'UIDPLUS',
        'LITERAL-',
        'UNSELECT',
        'NAMESPACE',
        'SEARCHRES',
        'LIST-STATUS',
        'STATUS=SIZE',
    ];

    /**
     * The mailbox capabilities.
     *
     * @var array<string, Capability>
     */
    protected array $items;

    /**
     * Constructor.
     *
     * @param  array<string, Capability>  $items
     */
    protected function __construct(array $items)
    {
        $this->items = $items;
    }

    /**
     * Create a capability collection from the given items.
     */
    public static function from(Capability ...$capabilities): static
    {
        $items = [];

        foreach ($capabilities as $capability) {
            $items[$capability->name()] = $capability;
        }

        return new static($items);
    }

    /**
     * Get the capability items.
     *
     * @return array<string, Capability>
     */
    public function items(): array
    {
        return $this->items;
    }

    /**
     * Get the names of all advertised capabilities.
     */
    public function all(): array
    {
        return array_keys($this->items);
    }

    /**
     * Determine if the server advertised the exact capability.
     */
    public function has(string $capability): bool
    {
        return isset($this->items[strtoupper($capability)]);
    }

    /**
     * Determine if the capability is supported.
     */
    public function supports(string $capability): bool
    {
        return (bool) $this->find($capability)
            || $this->supportsImplicitly($capability);
    }

    /**
     * Ensure the server supports the required capability.
     *
     * @throws ImapCapabilityException
     */
    public function require(string $capability): void
    {
        if (! $this->supports($capability)) {
            throw new ImapCapabilityException("The IMAP server does not support the [$capability] capability.");
        }
    }

    /**
     * Dual-version servers remain in rev1 mode until rev2 is enabled.
     *
     * @see https://www.rfc-editor.org/rfc/rfc9051#appendix-A
     */
    public function usesImap4Rev2(): bool
    {
        return $this->enabled('IMAP4REV2')
            || ($this->has('IMAP4REV2') && ! $this->has('IMAP4REV1'));
    }

    /**
     * Determine if the capability was explicitly enabled.
     */
    public function enabled(string $capability): bool
    {
        return ($this->items[strtoupper($capability)] ?? null)?->enabled() ?? false;
    }

    /**
     * Determine if the IMAP version or another extension implies support.
     *
     * @see https://www.rfc-editor.org/rfc/rfc7162#section-3.2.2
     */
    protected function supportsImplicitly(string $capability): bool
    {
        $capability = strtoupper($capability);

        if ($capability === 'CONDSTORE') {
            return $this->has('QRESYNC');
        }

        return $this->usesImap4Rev2()
            && in_array($capability, static::IMAP4REV2_CAPABILITIES, true);
    }

    /**
     * Find a supported capability.
     */
    protected function find(string $capability): ?Capability
    {
        foreach ($this->items as $item) {
            if ($item->matches($capability)) {
                return $item;
            }
        }

        return null;
    }
}
