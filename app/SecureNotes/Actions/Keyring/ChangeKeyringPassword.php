<?php

declare(strict_types=1);

namespace App\SecureNotes\Actions\Keyring;

use App\SecureNotes\Crypto\Keyring\Keyring;
use App\SecureNotes\Crypto\Unlock\Credentials;
use App\SecureNotes\Crypto\Unlock\UnlockCredentials;
use App\SecureNotes\Exceptions\HardwareKeyUnavailable;
use App\SecureNotes\Exceptions\InvalidCredentials;
use App\SecureNotes\Exceptions\KeyringUnavailable;

final readonly class ChangeKeyringPassword
{
    public function __construct(
        private Keyring $keyring,
        private Credentials $credentials,
    ) {}

    /**
     * Rewrites the keyring's password record only: no container is touched.
     *
     * @param  UnlockCredentials  $current  the current password, or the recovery key
     *
     * @throws KeyringUnavailable
     * @throws InvalidCredentials
     * @throws HardwareKeyUnavailable
     */
    public function execute(UnlockCredentials $current, string $newPassword): void
    {
        Credentials::assertPassword($newPassword);

        $records = $this->keyring->records($current);

        try {
            $records->save($this->credentials->changePassword($records->encryption(), $records->masterKey(), $newPassword));
        } finally {
            $records->wipe();
        }
    }
}
