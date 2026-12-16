<?php

declare(strict_types=1);

/**
 * The test's own temporary home (TestCase made it, with a cheap Argon2id). Kept under mdvrc's name, so its ported
 * tests read the same.
 */
function useTemporaryHome(): string
{
    return test()->home;
}
