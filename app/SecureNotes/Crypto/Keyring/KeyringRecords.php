<?php

declare(strict_types=1);

namespace App\SecureNotes\Crypto\Keyring;

use App\SecureNotes\Crypto\Unlock\UnlockRecords;
use App\SecureNotes\Data\EncryptionConfig;
use App\SecureNotes\Data\KeyringConfig;
use LogicException;

/**
 * The keyring's unlock records with its master key, for changing how the keyring is unlocked. Wipe it when done.
 */
final class KeyringRecords implements UnlockRecords
{
    private ?string $masterKey;

    public function __construct(
        private KeyringConfig $config,
        string $masterKey,
        private readonly KeyringStore $store,
    ) {
        $this->masterKey = $masterKey;
    }

    public function encryption(): EncryptionConfig
    {
        return $this->config->encryption;
    }

    public function masterKey(): string
    {
        return $this->masterKey ?? throw new LogicException('The keyring records were wiped.');
    }

    public function save(EncryptionConfig $encryption): void
    {
        $this->config = $this->config->withEncryption($encryption);
        $this->store->save($this->config);
    }

    public function wipe(): void
    {
        if ($this->masterKey !== null) {
            sodium_memzero($this->masterKey);
            $this->masterKey = null;
        }
    }

    public function __destruct()
    {
        $this->wipe();
    }
}
