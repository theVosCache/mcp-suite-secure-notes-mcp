<?php

declare(strict_types=1);

namespace App\SecureNotes\Exceptions;

use RuntimeException;

class DecryptionFailed extends RuntimeException
{
    public static function make(): self
    {
        return new self('Unable to decrypt data. The key is wrong or the data was modified.');
    }
}
