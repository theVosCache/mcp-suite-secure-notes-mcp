<?php

declare(strict_types=1);

namespace App\SecureNotes\Containers;

use App\SecureNotes\Crypto\Unlock\UnlockRecords;
use App\SecureNotes\Data\EncryptionConfig;
use App\SecureNotes\Enums\Protection;
use InvalidArgumentException;

/**
 * The unlock records of an open container with its own password. Saving updates the config and the session.
 */
final readonly class OwnRecords implements UnlockRecords
{
    public function __construct(
        private ContainerSession $session,
        private ContainerStore $store,
    ) {
        throw_if($session->config()->protection !== Protection::Own || $session->masterKey() === null, InvalidArgumentException::class, 'Only an unlocked project or space with its own password has unlock records. A keyring one is set up through the keyring.');
    }

    public function encryption(): EncryptionConfig
    {
        return $this->session->config()->ownEncryption();
    }

    public function masterKey(): string
    {
        return (string) $this->session->masterKey();
    }

    public function save(EncryptionConfig $encryption): void
    {
        $updated = $this->session->config()->withEncryption($encryption);
        $this->store->save($updated);
        $this->session->updateConfig($updated);
    }
}
