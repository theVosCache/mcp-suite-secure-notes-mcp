<?php

declare(strict_types=1);

namespace App\SecureNotes\Crypto\Unlock;

use Closure;

/**
 * Carries the PIN of a hardware key from the lock screen to the key tool for the length of one unlock, so the
 * PIN does not have to be asked on the terminal. A singleton, and deliberately without any reference to the key
 * tool, so it is safe whichever of them was resolved first.
 */
final class PinHandover
{
    private ?string $pin = null;

    public function pin(): ?string
    {
        return $this->pin;
    }

    /**
     * Runs $work with the PIN available, and forgets it afterwards, also when $work throws.
     *
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    public function with(string $pin, Closure $work): mixed
    {
        $this->pin = $pin;

        try {
            return $work();
        } finally {
            $this->pin = null;
        }
    }
}
