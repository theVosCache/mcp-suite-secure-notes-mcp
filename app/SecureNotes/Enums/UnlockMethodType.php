<?php

declare(strict_types=1);

namespace App\SecureNotes\Enums;

enum UnlockMethodType: string
{
    case Password = 'password';
    case Recovery = 'recovery';

    /** A hardware key that unlocks the project on its own (password OR key). */
    case Fido2 = 'fido2';

    /** Password and hardware key together (password AND key). */
    case PasswordFido2 = 'password_fido2';

    public function label(): string
    {
        return match ($this) {
            self::Password => 'Password',
            self::Recovery => 'Recovery key',
            self::Fido2 => 'Hardware key',
            self::PasswordFido2 => 'Password + hardware key',
        };
    }

    public function usesHardware(): bool
    {
        return $this === self::Fido2 || $this === self::PasswordFido2;
    }
}
