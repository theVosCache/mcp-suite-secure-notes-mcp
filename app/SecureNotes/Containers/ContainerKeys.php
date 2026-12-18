<?php

declare(strict_types=1);

namespace App\SecureNotes\Containers;

use App\SecureNotes\Crypto\Keyring\UnlockedKeyring;
use App\SecureNotes\Crypto\Unlock\UnlockCredentials;
use App\SecureNotes\Crypto\Unlock\UnlockService;
use App\SecureNotes\Data\ContainerConfig;
use App\SecureNotes\Enums\Protection;
use App\SecureNotes\Exceptions\DecryptionFailed;
use App\SecureNotes\Exceptions\HardwareKeyUnavailable;
use App\SecureNotes\Exceptions\InvalidCredentials;
use App\SecureNotes\Exceptions\KeyringUnavailable;

/**
 * Gets the master key of a container by its protection: unsealed with the unlocked keyring, or unwrapped with the
 * container's own credentials.
 */
final readonly class ContainerKeys
{
    public function __construct(private UnlockService $unlock) {}

    /**
     * @return string|null the master key, or null for a container without a password
     *
     * @throws KeyringUnavailable when it needs the keyring and none was unlocked, or another keyring sealed it
     * @throws InvalidCredentials
     * @throws HardwareKeyUnavailable
     */
    public function masterKey(ContainerConfig $config, ?UnlockedKeyring $keyring = null, ?UnlockCredentials $own = null): ?string
    {
        return match ($config->protection) {
            Protection::None => null,
            Protection::Keyring => $this->fromKeyring($config, $keyring),
            Protection::Own => $own === null
                ? throw InvalidCredentials::make()
                : $this->unlock->unlock($config->ownEncryption(), $own),
        };
    }

    private function fromKeyring(ContainerConfig $config, ?UnlockedKeyring $keyring): string
    {
        if ($keyring === null || $keyring->isWiped()) {
            throw KeyringUnavailable::missing();
        }

        $seal = $config->keyringSeal();
        if ($seal->keyringId !== $keyring->id) {
            throw KeyringUnavailable::otherKeyring($config->name);
        }

        return $keyring->unseal($seal) ?? throw DecryptionFailed::make();
    }
}
