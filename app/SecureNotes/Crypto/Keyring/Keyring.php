<?php

declare(strict_types=1);

namespace App\SecureNotes\Crypto\Keyring;

use App\SecureNotes\Containers\Keypairs;
use App\SecureNotes\Crypto\CryptoService;
use App\SecureNotes\Crypto\Unlock\UnlockCredentials;
use App\SecureNotes\Crypto\Unlock\UnlockService;
use App\SecureNotes\Data\KeyringSeal;
use App\SecureNotes\Enums\UnlockMethodType;
use App\SecureNotes\Exceptions\HardwareKeyUnavailable;
use App\SecureNotes\Exceptions\InvalidCredentials;
use App\SecureNotes\Exceptions\KeyringUnavailable;

/**
 * Seals container master keys to the keyring, and unlocks it. Sealing needs only the public key, so a new
 * container joins the keyring without anything being unlocked.
 */
final readonly class Keyring
{
    public function __construct(
        private KeyringStore $store,
        private UnlockService $unlock,
        private Keypairs $keypairs,
        private CryptoService $crypto,
    ) {}

    public function exists(): bool
    {
        return $this->store->exists();
    }

    /**
     * @throws KeyringUnavailable
     */
    public function seal(string $masterKey): KeyringSeal
    {
        $keyring = $this->store->get();
        $public = $keyring->keypair->publicKey() ?? throw KeyringUnavailable::damaged();

        return new KeyringSeal($keyring->id, base64_encode($this->crypto->seal($masterKey, $public)));
    }

    /**
     * Unlock the keyring with what the user offered. The caller wipes the result when done.
     *
     * @throws KeyringUnavailable
     * @throws InvalidCredentials
     * @throws HardwareKeyUnavailable
     */
    public function unlock(UnlockCredentials $credentials): UnlockedKeyring
    {
        $keyring = $this->store->get();
        $masterKey = $this->unlock->unlock($keyring->encryption, $credentials);

        try {
            $public = $keyring->keypair->publicKey();
            $secret = $this->keypairs->secretKey($keyring->keypair, $masterKey);
        } finally {
            $this->crypto->wipe($masterKey);
        }

        if ($public === null || $secret === null) {
            throw KeyringUnavailable::damaged();
        }
        // A public key swapped in keyring.json would make new containers seal their keys to someone else's key.
        if (! hash_equals($this->crypto->publicKeyFromSecret($secret), $public)) {
            $this->crypto->wipe($secret);

            throw KeyringUnavailable::tampered();
        }

        return new UnlockedKeyring($keyring->id, $public, $secret, $this->crypto);
    }

    /**
     * Check credentials against the keyring without keeping anything: the keyring is unlocked and wiped at once.
     *
     * @throws KeyringUnavailable
     * @throws InvalidCredentials
     * @throws HardwareKeyUnavailable
     */
    public function verify(UnlockCredentials $credentials): UnlockMethodType
    {
        $keyring = $this->store->get();
        [$masterKey, $type] = $this->unlock->unlockWithType($keyring->encryption, $credentials);
        try {
            $public = $keyring->keypair->publicKey();
            $secret = $this->keypairs->secretKey($keyring->keypair, $masterKey);
        } finally {
            $this->crypto->wipe($masterKey);
        }
        if ($public === null || $secret === null) {
            throw KeyringUnavailable::damaged();
        }
        $matches = hash_equals($this->crypto->publicKeyFromSecret($secret), $public);
        $this->crypto->wipe($secret);
        if (! $matches) {
            throw KeyringUnavailable::tampered();
        }

        return $type;
    }

    /**
     * The keyring's unlock records with its master key, for changing how it is unlocked. The caller wipes them.
     *
     * @throws KeyringUnavailable
     * @throws InvalidCredentials
     * @throws HardwareKeyUnavailable
     */
    public function records(UnlockCredentials $credentials): KeyringRecords
    {
        $config = $this->store->get();

        return new KeyringRecords($config, $this->unlock->unlock($config->encryption, $credentials), $this->store);
    }
}
