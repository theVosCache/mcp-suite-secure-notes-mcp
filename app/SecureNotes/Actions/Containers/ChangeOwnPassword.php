<?php

declare(strict_types=1);

namespace App\SecureNotes\Actions\Containers;

use App\SecureNotes\Containers\ContainerSession;
use App\SecureNotes\Containers\ContainerStore;
use App\SecureNotes\Crypto\Unlock\Credentials;
use App\SecureNotes\Enums\Protection;
use InvalidArgumentException;

final readonly class ChangeOwnPassword
{
    public function __construct(
        private Credentials $credentials,
        private ContainerStore $store,
    ) {}

    /**
     * Rewrites the password record of a container with its own password. The vault is not touched.
     */
    public function execute(ContainerSession $session, string $newPassword): void
    {
        $config = $session->config();
        $masterKey = $session->masterKey();

        throw_if($config->protection !== Protection::Own || $masterKey === null, InvalidArgumentException::class, 'Only an unlocked project or space with its own password has one to change.');

        $updated = $config->withEncryption($this->credentials->changePassword($config->ownEncryption(), $masterKey, $newPassword));
        $this->store->save($updated);
        $session->updateConfig($updated);
    }
}
