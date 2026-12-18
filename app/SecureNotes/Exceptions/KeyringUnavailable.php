<?php

declare(strict_types=1);

namespace App\SecureNotes\Exceptions;

use RuntimeException;

/**
 * The keyring cannot be used for what was asked. The message is meant for the user.
 */
class KeyringUnavailable extends RuntimeException
{
    public static function missing(): self
    {
        return new self('There is no keyring yet. Create one with `securenotes keyring:create` or in the dashboard.');
    }

    public static function exists(): self
    {
        return new self('There already is a keyring.');
    }

    public static function damaged(): self
    {
        return new self('keyring.json cannot be read. Restore it from a backup.');
    }

    public static function tampered(): self
    {
        return new self('The public key in keyring.json does not belong to the keyring: someone may have changed the file. Nothing was unlocked; restore keyring.json from a backup.');
    }

    public static function otherKeyring(string $name): self
    {
        return new self("'{$name}' is sealed to another keyring than the one in this securenotes home.");
    }
}
