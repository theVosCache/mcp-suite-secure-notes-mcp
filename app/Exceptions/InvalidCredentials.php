<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

class InvalidCredentials extends RuntimeException
{
    public static function make(): self
    {
        return new self('Wrong password or recovery key.');
    }
}
