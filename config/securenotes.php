<?php

declare(strict_types=1);

return [

    // Argon2id cost for new passwords: libsodium's "moderate" by default. Tests use a cheap one (phpunit.xml.dist).
    // The cost used is stored with each password record, so changing it only affects new records.
    'kdf' => [
        'ops' => (int) env('SECURENOTES_KDF_OPS', SODIUM_CRYPTO_PWHASH_OPSLIMIT_MODERATE),
        'mem' => (int) env('SECURENOTES_KDF_MEM', SODIUM_CRYPTO_PWHASH_MEMLIMIT_MODERATE),
    ],

];
