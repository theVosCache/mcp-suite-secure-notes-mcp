<?php

declare(strict_types=1);

namespace App\SecureNotes\Enums;

/**
 * What a project may do with a space it is linked to.
 */
enum LinkMode: string
{
    case Read = 'read';
    case Write = 'write';

    public function allowsWrite(): bool
    {
        return $this === self::Write;
    }

    public function toggled(): self
    {
        return $this === self::Read ? self::Write : self::Read;
    }
}
