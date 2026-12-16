<?php

declare(strict_types=1);

namespace App\Actions\Containers;

use App\Containers\ContainerSession;
use App\Data\ContainerConfig;
use App\Exceptions\HardwareKeyUnavailable;
use App\Exceptions\InvalidCredentials;
use App\Exceptions\KeyringUnavailable;
use App\Unlock\UnlockCredentials;
use App\Vault\LockedVault;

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
