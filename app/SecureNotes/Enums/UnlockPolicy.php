<?php

declare(strict_types=1);

namespace App\SecureNotes\Enums;

/**
 * How a project can be opened. The recovery key always works in every policy.
 */
enum UnlockPolicy: string
{
    case PasswordOnly = 'password';
    case PasswordOrKey = 'password_or_key';
    case PasswordAndKey = 'password_and_key';

    public function label(): string
    {
        return match ($this) {
            self::PasswordOnly => 'password',
            self::PasswordOrKey => 'password OR hardware key',
            self::PasswordAndKey => 'password AND hardware key',
        };
    }
}
