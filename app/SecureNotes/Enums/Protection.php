<?php

declare(strict_types=1);

namespace App\SecureNotes\Enums;

/**
 * How a project or space is protected.
 */
enum Protection: string
{
    /** Plain files. */
    case None = 'none';

    /** The master key is sealed to the keyring: unlocking the keyring opens it. */
    case Keyring = 'keyring';

    /** Its own password, recovery key and hardware keys. The keyring cannot open it. */
    case Own = 'own';

    public function label(): string
    {
        return match ($this) {
            self::None => 'no password',
            self::Keyring => 'keyring',
            self::Own => 'own password',
        };
    }

    public function isEncrypted(): bool
    {
        return $this !== self::None;
    }
}
