<?php

declare(strict_types=1);

namespace App\SecureNotes\Server\Access;

/**
 * The short code an access request shows in the chat and in the dashboard, so the user approves the request their
 * own AI made. Letters and digits that cannot be mixed up (no 0/O, 1/I/L).
 */
final class AccessCode
{
    private const string ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

    public static function generate(): string
    {
        $code = '';
        for ($i = 0; $i < 6; $i++) {
            $code .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
        }

        return substr($code, 0, 3).'-'.substr($code, 3);
    }
}
