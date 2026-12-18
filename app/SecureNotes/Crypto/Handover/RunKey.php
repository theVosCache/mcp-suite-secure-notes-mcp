<?php

declare(strict_types=1);

namespace App\SecureNotes\Crypto\Handover;

use App\SecureNotes\Crypto\CryptoService;
use LogicException;

/**
 * The service's key pair for one run: made when the service starts, its secret half in memory only, wiped when the
 * service ends. A TUI seals a container's master key to the public half (SealedHandover), so no password and no
 * unsealed key crosses the socket. A seal made for an earlier run opens nothing.
 */
final class RunKey
{
    private ?string $secret;

    private function __construct(private readonly CryptoService $crypto, private readonly string $public, string $secret)
    {
        $this->secret = $secret;
    }

    public static function generate(CryptoService $crypto): self
    {
        $pair = $crypto->generateKeypair();

        return new self($crypto, $pair['public'], $pair['secret']);
    }

    public function publicKey(): string
    {
        return $this->public;
    }

    /**
     * The message sealed to this run key, or null when it was sealed to another key, was changed, or the key is wiped.
     */
    public function open(string $sealed): ?string
    {
        if ($this->secret === null) {
            return null;
        }

        return $this->crypto->unseal($sealed, $this->public, $this->secret);
    }

    public function isWiped(): bool
    {
        return $this->secret === null;
    }

    public function wipe(): void
    {
        $this->crypto->wipe($this->secret);
        $this->secret = null;
    }

    public function __serialize(): array
    {
        throw new LogicException('A run key is never serialized.');
    }
}
