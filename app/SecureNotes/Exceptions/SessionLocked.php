<?php

declare(strict_types=1);

namespace App\SecureNotes\Exceptions;

use RuntimeException;

/**
 * Something tried to read a project that is locked. The viewer normally checks the lock first, so
 * this is the safety net behind it.
 */
class SessionLocked extends RuntimeException
{
    public static function make(): self
    {
        return new self('The project is locked.');
    }
}
