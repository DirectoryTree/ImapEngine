<?php

namespace DirectoryTree\ImapEngine\Authentication;

use DirectoryTree\ImapEngine\AuthenticatorInterface;
use DirectoryTree\ImapEngine\Enums\ImapAuthMechanism;
use SensitiveParameter;

class XOAuth2 implements AuthenticatorInterface
{
    /**
     * Constructor.
     */
    public function __construct(
        protected string $user,
        #[SensitiveParameter] protected string $token,
    ) {}

    /**
     * {@inheritDoc}
     */
    public function mechanism(): string
    {
        return ImapAuthMechanism::XOAuth2->value;
    }

    /**
     * {@inheritDoc}
     */
    public function initial(): string
    {
        return "user=$this->user\1auth=Bearer $this->token\1\1";
    }

    /**
     * {@inheritDoc}
     */
    public function respond(string $challenge): string
    {
        return '';
    }
}
