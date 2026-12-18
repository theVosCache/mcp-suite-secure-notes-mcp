<?php

declare(strict_types=1);

namespace App\SecureNotes\Containers;

use App\SecureNotes\Crypto\Vault\EncryptedVault;
use App\SecureNotes\Crypto\Vault\LockedVault;
use App\SecureNotes\Crypto\Vault\ReadOnlyVault;
use App\SecureNotes\Crypto\Vault\Vault;
use App\SecureNotes\Data\ContainerConfig;

/**
 * An opened project or space: its config, the vault and (for encrypted containers) the unlocked master key.
 * Lives only in the memory of the process that holds it (the service, from phase 3). An encrypted container can be
 * locked again, which wipes the key and swaps the vault for one that refuses everything.
 */
final class ContainerSession
{
    public function __construct(
        private ContainerConfig $config,
        private Vault $vault,
        private ?string $masterKey,
        private bool $locked = false,
    ) {}

    /**
     * A session for an encrypted container that has not been unlocked yet.
     */
    public static function locked(ContainerConfig $config): self
    {
        return new self($config, new LockedVault, null, true);
    }

    public function config(): ContainerConfig
    {
        return $this->config;
    }

    public function vault(): Vault
    {
        return $this->vault;
    }

    public function masterKey(): ?string
    {
        return $this->masterKey;
    }

    public function isEncrypted(): bool
    {
        return $this->config->isEncrypted();
    }

    public function isLocked(): bool
    {
        return $this->locked;
    }

    /**
     * After a protection change: the new config, vault and key.
     */
    public function replace(ContainerConfig $config, Vault $vault, ?string $masterKey): void
    {
        if ($this->vault !== $vault) {
            self::wipeVault($this->vault);
        }

        if ($this->masterKey !== null && $this->masterKey !== $masterKey) {
            sodium_memzero($this->masterKey);
        }

        $this->config = $config;
        $this->vault = $vault;
        $this->masterKey = $masterKey;
        $this->locked = false;
    }

    public function updateConfig(ContainerConfig $config): void
    {
        $this->config = $config;
    }

    /**
     * Take the key and vault of an unlocked container.
     */
    public function unlock(string $masterKey, Vault $vault): void
    {
        $this->masterKey = $masterKey;
        $this->vault = $vault;
        $this->locked = false;
    }

    /**
     * Wipe the key and refuse everything until unlocked again. A container without a password has nothing to lock
     * and stays open.
     */
    public function lock(): void
    {
        if ($this->isEncrypted()) {
            $this->close();
        }
    }

    /**
     * Wipe a vault's copy of the key, also through a read-only wrapper.
     */
    private static function wipeVault(Vault $vault): void
    {
        if ($vault instanceof ReadOnlyVault) {
            $vault = $vault->inner();
        }
        if ($vault instanceof EncryptedVault) {
            $vault->wipe();
        }
    }

    /**
     * Forget every key: the session's and its vault's copy. An encrypted session is locked afterwards and refuses
     * everything; a plain one has no key and stays as it was.
     */
    public function close(): void
    {
        self::wipeVault($this->vault);

        if ($this->masterKey !== null) {
            sodium_memzero($this->masterKey);
            $this->masterKey = null;
        }

        if ($this->isEncrypted()) {
            $this->vault = new LockedVault;
            $this->locked = true;
        }
    }
}
