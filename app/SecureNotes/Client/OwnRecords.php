<?php

declare(strict_types=1);

namespace App\SecureNotes\Client;

use App\SecureNotes\Containers\Keypairs;
use App\SecureNotes\Crypto\CryptoService;
use App\SecureNotes\Crypto\Unlock\Credentials;

/**
 * Makes the unlock records of a new container with its own password in the client: the password and the new master
 * key stay here; the service gets the records (wrapped keys) and the keypair (its secret half encrypted).
 */
final readonly class OwnRecords
{
    /**
     * @return array{encryption: array<string, mixed>, keypair: array<string, mixed>, recovery_key: string}
     */
    public static function make(string $password): array
    {
        $enrolled = resolve(Credentials::class)->enroll($password);
        $masterKey = $enrolled['master_key'];
        try {
            return [
                'encryption' => $enrolled['encryption']->toArray(),
                'keypair' => resolve(Keypairs::class)->generate($masterKey)->toArray(),
                'recovery_key' => $enrolled['recovery_key'],
            ];
        } finally {
            resolve(CryptoService::class)->wipe($masterKey);
        }
    }
}
