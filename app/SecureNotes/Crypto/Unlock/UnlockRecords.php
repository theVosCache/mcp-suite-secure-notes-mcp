<?php

declare(strict_types=1);

namespace App\SecureNotes\Crypto\Unlock;

use App\SecureNotes\Data\EncryptionConfig;

/**
 * Unlock records together with the master key they protect, and where they are saved: the keyring, or a container
 * with its own password. Lets the hardware key actions work on both.
 */
interface UnlockRecords
{
    public function encryption(): EncryptionConfig;

    public function masterKey(): string;

    public function save(EncryptionConfig $encryption): void;
}
