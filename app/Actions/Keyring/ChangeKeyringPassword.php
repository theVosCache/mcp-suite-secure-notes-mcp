<?php

declare(strict_types=1);

namespace App\Actions\Keyring;

use App\Exceptions\HardwareKeyUnavailable;
use App\Exceptions\InvalidCredentials;
use App\Exceptions\KeyringUnavailable;
use App\Keyring\Keyring;
use App\Unlock\Credentials;
use App\Unlock\UnlockCredentials;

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
