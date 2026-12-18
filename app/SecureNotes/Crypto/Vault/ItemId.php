<?php

declare(strict_types=1);

namespace App\SecureNotes\Crypto\Vault;

use InvalidArgumentException;

/**
 * Items are stored under random ids, so file names never reveal titles.
 */
final class ItemId
{
    public static function generate(): string
    {
        return bin2hex(random_bytes(16));
    }

    public static function isValid(string $id): bool
    {
        return preg_match('/^[a-f0-9]{32}$/', $id) === 1;
    }

    public static function assertValid(string $id): void
    {
        throw_unless(self::isValid($id), InvalidArgumentException::class, 'Invalid item id.');
    }
}
