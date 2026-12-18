<?php

declare(strict_types=1);

namespace App\SecureNotes\Crypto\Unlock;

/**
 * The outcome of a stage that did not fail but may not have gone all the way, such as a space that is
 * left locked because it asks for its own password.
 */
final readonly class UnlockResult
{
    public const string GREEN = 'green';

    public const string RED = 'red';

    public function __construct(
        public string $detail,
        public string $state = self::GREEN,
    ) {}
}
