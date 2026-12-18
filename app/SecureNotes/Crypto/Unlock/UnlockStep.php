<?php

declare(strict_types=1);

namespace App\SecureNotes\Crypto\Unlock;

use Closure;

/**
 * One visible stage of an unlock, such as checking the credentials or loading the notes.
 */
final readonly class UnlockStep
{
    /**
     * @param  string  $label  what the indicator is called, such as "Credentials"
     * @param  Closure(): (string|UnlockResult)  $run  does the work and returns a short result for the indicator ("3 items"), or an UnlockResult to leave the light red; throws when it fails
     */
    public function __construct(
        public string $label,
        public Closure $run,
    ) {}
}
