<?php

declare(strict_types=1);

return [

    // Argon2id cost for new passwords: libsodium's "moderate" by default. Tests use a cheap one (phpunit.xml.dist).
    // The cost used is stored with each password record, so changing it only affects new records.
    'kdf' => [
        'ops' => (int) env('SECURENOTES_KDF_OPS', SODIUM_CRYPTO_PWHASH_OPSLIMIT_MODERATE),
        'mem' => (int) env('SECURENOTES_KDF_MEM', SODIUM_CRYPTO_PWHASH_MEMLIMIT_MODERATE),
    ],

    // A container nobody touched (no key press in a TUI that holds it, no AI call on it) for this long is locked
    // (decision 12); 0 is off.
    'idle_lock_seconds' => (int) env('SECURENOTES_IDLE_LOCK_SECONDS', 1800),

    // How long the finished stages of an unlock stay on the lock screen, in milliseconds (0 in tests).
    'unlock_pause_ms' => (int) env('SECURENOTES_UNLOCK_PAUSE_MS', 500),

];
