<?php

declare(strict_types=1);

namespace App\Keyring;

use App\Containers\Keypairs;
use App\Crypto\CryptoService;
use App\Data\KeyringSeal;
use App\Enums\UnlockMethodType;
use App\Exceptions\HardwareKeyUnavailable;
use App\Exceptions\InvalidCredentials;
use App\Exceptions\KeyringUnavailable;
use App\Unlock\UnlockCredentials;
use App\Unlock\UnlockService;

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
        [$masterKey, $type] = $this->unlock->unlockWithType($this->store->get()->encryption, $credentials);
        $this->crypto->wipe($masterKey);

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
