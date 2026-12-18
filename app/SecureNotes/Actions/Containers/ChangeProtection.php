<?php

declare(strict_types=1);

namespace App\SecureNotes\Actions\Containers;

use App\SecureNotes\Containers\ContainerSession;
use App\SecureNotes\Containers\Keypairs;
use App\SecureNotes\Crypto\CryptoService;
use App\SecureNotes\Crypto\Keyring\Keyring;
use App\SecureNotes\Crypto\Unlock\Credentials;
use App\SecureNotes\Crypto\Vault\VaultMigrator;
use App\SecureNotes\Data\Keypair;
use App\SecureNotes\Enums\Protection;
use App\SecureNotes\Exceptions\KeyringUnavailable;
use InvalidArgumentException;

final readonly class ChangeProtection
{
    public function __construct(
        private VaultMigrator $migrator,
        private Keyring $keyring,
        private Credentials $credentials,
        private Keypairs $keypairs,
        private CryptoService $crypto,
    ) {}

    /**
     * Move an open container to another protection: none, the keyring, or its own password. Every item is copied
     * into a new vault generation under a new master key, so the old key no longer opens anything new.
     *
     * @param  string|null  $password  the new own password, for Protection::Own
     * @return string|null the new recovery key for Protection::Own, shown to the user once
     *
     * @throws InvalidArgumentException
     * @throws KeyringUnavailable when moving to the keyring and there is none
     */
    public function execute(ContainerSession $session, Protection $target, ?string $password = null): ?string
    {
        $config = $session->config();

        throw_if($session->isLocked(), InvalidArgumentException::class, 'Unlock it first.');

        if ($config->protection === $target) {
            throw new InvalidArgumentException("It already uses {$target->label()}.");
        }

        $oldKey = $session->masterKey();
        $recoveryKey = null;

        [$newKey, $seal, $encryption] = match ($target) {
            Protection::None => [null, null, null],
            Protection::Keyring => (function (): array {
                $key = $this->crypto->randomKey();

                return [$key, $this->keyring->seal($key), null];
            })(),
            Protection::Own => (function () use ($password, &$recoveryKey): array {
                $enrolled = $this->credentials->enroll($password ?? throw new InvalidArgumentException('A password is required.'));
                $recoveryKey = $enrolled['recovery_key'];

                return [$enrolled['master_key'], null, $enrolled['encryption']];
            })(),
        };

        $this->migrator->migrate($session, $config->withProtection($target, $seal, $encryption, $this->keypair($config->keypair, $oldKey, $newKey)), $newKey);

        return $recoveryKey;
    }

    /**
     * Keep the keypair (things sealed to it stay readable), moved to the new key. A plain container has none.
     */
    private function keypair(?Keypair $current, ?string $oldKey, ?string $newKey): ?Keypair
    {
        if ($newKey === null) {
            return null;
        }

        if ($current !== null && $oldKey !== null) {
            return $this->keypairs->rekey($current, $oldKey, $newKey) ?? $this->keypairs->generate($newKey);
        }

        return $this->keypairs->generate($newKey);
    }
}
