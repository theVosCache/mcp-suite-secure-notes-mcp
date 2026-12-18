<?php

declare(strict_types=1);

namespace App\SecureNotes\Exceptions;

use InvalidArgumentException;

/**
 * A note was changed by someone else after it was read, so saving over it would lose that change.
 */
class NoteConflict extends InvalidArgumentException
{
    public static function make(): self
    {
        return new self('This note was changed elsewhere after you read it. Read it again before changing it.');
    }
}
