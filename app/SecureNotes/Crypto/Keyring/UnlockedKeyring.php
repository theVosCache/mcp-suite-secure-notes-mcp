<?php

declare(strict_types=1);

namespace App\SecureNotes\Crypto\Keyring;

use App\SecureNotes\Crypto\CryptoService;
use App\SecureNotes\Data\KeyringSeal;

/**
 * The keyring's secret key, in memory, for as long as it takes to open what the viewer shows. Wipe it right after:
 * the viewer keeps the keys of the containers it opened, not this one.
 */
final class UnlockedKeyring
{
    private ?string $secretKey;

    public function __construct(
        public readonly string $id,
        private readonly string $publicKey,
        string $secretKey,
        private readonly CryptoService $crypto,
    ) {
        $this->secretKey = $secretKey;
    }

    /**
     * The master key in a seal, or null when the seal belongs to another keyring or does not open.
     */
    public function unseal(KeyringSeal $seal): ?string
    {
        if ($this->secretKey === null || $seal->keyringId !== $this->id) {
            return null;
        }

        $sealed = base64_decode($seal->sealedMasterKey, true);

        return $sealed === false ? null : $this->crypto->unseal($sealed, $this->publicKey, $this->secretKey);
    }

    public function isWiped(): bool
    {
        return $this->secretKey === null;
    }

    public function wipe(): void
    {
        if ($this->secretKey !== null) {
            $this->crypto->wipe($this->secretKey);
            $this->secretKey = null;
        }
    }

    public function __destruct()
    {
        $this->wipe();
    }
}
