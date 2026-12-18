<?php

declare(strict_types=1);

namespace App\SecureNotes\Crypto\Unlock;

use App\SecureNotes\Data\KdfParams;
use App\SecureNotes\Enums\UnlockMethodType;
use App\SecureNotes\Exceptions\HardwareKeyUnavailable;

/**
 * One way of getting at a master key: the keyring's, or that of a container with its own password. Each
 * method stores its own wrapped copy of the key in the config. Enrolling lives on the concrete classes.
 */
interface UnlockMethod
{
    public function type(): UnlockMethodType;

    /**
     * @param  array<string, mixed>  $record
     * @return string|null the master key, or null when this method does not apply to the offered
     *                     credentials or they are wrong
     *
     * @throws HardwareKeyUnavailable when a needed key cannot be used
     */
    public function unwrap(array $record, UnlockCredentials $credentials, KdfParams $kdf): ?string;
}
