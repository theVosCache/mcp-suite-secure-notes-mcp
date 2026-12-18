<?php

declare(strict_types=1);

namespace App\SecureNotes\Crypto\Unlock;

/**
 * What the user offers to open the keyring or a container: something they typed (a password or a recovery key),
 * and/or the wish to use a hardware key on its own.
 */
final readonly class UnlockCredentials
{
    public function __construct(
        public ?string $typed = null,
        public bool $hardware = false,
    ) {}

    public static function typed(string $secret): self
    {
        return new self($secret);
    }

    public static function hardware(): self
    {
        return new self(null, true);
    }
}
