<?php

declare(strict_types=1);

namespace App\SecureNotes\Crypto\Vault;

use App\SecureNotes\Exceptions\SessionLocked;

/**
 * What a locked session holds instead of a vault: it refuses everything.
 */
final class LockedVault implements Vault
{
    public function read(string $id): ?string
    {
        throw SessionLocked::make();
    }

    public function write(string $id, string $content): void
    {
        throw SessionLocked::make();
    }

    public function delete(string $id): void
    {
        throw SessionLocked::make();
    }

    public function ids(): array
    {
        throw SessionLocked::make();
    }

    public function version(): string
    {
        throw SessionLocked::make();
    }
}
