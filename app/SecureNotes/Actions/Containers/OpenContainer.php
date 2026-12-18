<?php

declare(strict_types=1);

namespace App\SecureNotes\Actions\Containers;

use App\SecureNotes\Containers\ContainerSession;
use App\SecureNotes\Crypto\Unlock\UnlockCredentials;
use App\SecureNotes\Crypto\Vault\LockedVault;
use App\SecureNotes\Data\ContainerConfig;
use App\SecureNotes\Exceptions\HardwareKeyUnavailable;
use App\SecureNotes\Exceptions\InvalidCredentials;
use App\SecureNotes\Exceptions\KeyringUnavailable;

final readonly class OpenContainer
{
    public function __construct(private UnlockContainer $unlock) {}

    /**
     * Open a project or space. One without a password opens right away; an encrypted one opens locked, or unlocked
     * when credentials are given (the keyring's for a keyring container, its own otherwise).
     *
     * @throws KeyringUnavailable
     * @throws InvalidCredentials
     * @throws HardwareKeyUnavailable
     */
    public function execute(ContainerConfig $config, ?UnlockCredentials $credentials = null): ContainerSession
    {
        if (! $config->isEncrypted()) {
            $session = new ContainerSession($config, new LockedVault, null, true);
            $this->unlock->open($session, null, null);

            return $session;
        }

        $session = ContainerSession::locked($config);
        if ($credentials !== null) {
            $this->unlock->execute($session, $credentials);
        }

        return $session;
    }
}
