<?php

declare(strict_types=1);

namespace App\SecureNotes\Client;

use App\SecureNotes\Data\KeyringConfig;
use Throwable;

/**
 * Tells the service that this client unlocked the keyring and found its public key belongs to its secret half
 * (Keyring::unlock and Keyring::verify check that), so the service seals new keyring containers to it this run.
 */
final class KeyringCheck
{
    /**
     * @return bool whether the service took it (it refuses a key keyring.json no longer holds)
     */
    public static function report(Caller $service, KeyringConfig $keyring): bool
    {
        try {
            $service->call('keyring.verified', ['public_key' => $keyring->keypair->public]);
        } catch (Throwable) {
            return false;
        }

        return true;
    }
}
