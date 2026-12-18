<?php

declare(strict_types=1);

namespace App\SecureNotes\Crypto\Unlock;

use Closure;

/**
 * The steps of one unlock attempt and the final hand-over. Throwing away a plan without finishing it
 * wipes the key it was carrying.
 */
final readonly class UnlockPlan
{
    /**
     * @param  list<UnlockStep>  $steps
     * @param  Closure(): void  $finish  hands over what was opened
     * @param  Closure(): void  $abort  wipes the key
     * @param  bool  $needsTouch  a hardware key has to be touched during the first step
     */
    public function __construct(
        public array $steps,
        private Closure $finish,
        private Closure $abort,
        public bool $needsTouch = false,
    ) {}

    public function finish(): void
    {
        ($this->finish)();
    }

    public function abort(): void
    {
        ($this->abort)();
    }
}
