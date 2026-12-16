<?php

declare(strict_types=1);

namespace App\Actions\Containers;

use App\Containers\ContainerKeys;
use App\Containers\ContainerSession;
use App\Containers\ContainerStore;
use App\Enums\Protection;
use App\Exceptions\HardwareKeyUnavailable;
use App\Exceptions\InvalidCredentials;
use App\Exceptions\KeyringUnavailable;
use App\Keyring\Keyring;
use App\Keyring\UnlockedKeyring;
use App\Unlock\UnlockCredentials;
use App\Vault\VaultFactory;

/**
 * Unlocks a session: the first unlock and every unlock after a lock. For a keyring container the credentials
 * unlock the keyring, which opens the container and is wiped again right after. Linked spaces are the service's
 * business (phase 3): this opens one container.
 */
final readonly class UnlockContainer
{
    public function __construct(
        private Keyring $keyring,
        private ContainerKeys $keys,
        private ContainerStore $store,
        private VaultFactory $vaults,
    ) {}

    /**
     * @throws KeyringUnavailable
     * @throws InvalidCredentials
     * @throws HardwareKeyUnavailable
     */
    public function execute(ContainerSession $session, UnlockCredentials $credentials): void
    {
        if (! $session->isLocked()) {
            return;
        }

        $keyring = $session->config()->protection === Protection::Keyring ? $this->keyring->unlock($credentials) : null;

        try {
            $this->open($session, $this->keys->masterKey($session->config(), $keyring, $credentials), $keyring);
        } finally {
            $keyring?->wipe();
        }
    }

    /**
     * Put an unlocked master key to use: open the vault.
     */
    public function open(ContainerSession $session, ?string $masterKey, ?UnlockedKeyring $keyring): void
    {
        $config = $session->config();
        $this->store->pruneVaultGenerations($config);

        $vault = $this->vaults->open($config, $masterKey);
        $masterKey === null ? $session->replace($config, $vault, null) : $session->unlock($masterKey, $vault);
    }
}
