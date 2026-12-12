<?php

namespace DirectoryTree\ImapEngine\Authentication;

use DirectoryTree\ImapEngine\AuthenticatorInterface;
use DirectoryTree\ImapEngine\Enums\ImapAuthMechanism;

class External implements AuthenticatorInterface
{
    /**
     * Constructor.
     */
    public function __construct(
        protected string $user = '',
    ) {}

    /**
     * {@inheritDoc}
     */
    public function mechanism(): string
    {
        return ImapAuthMechanism::External->value;
    }

    /**
     * {@inheritDoc}
     */
    public function initial(): string
    {
        return $this->user;
    }

    /**
     * {@inheritDoc}
     */
    public function respond(string $challenge): ?string
    {
        return null;
    }
}
