<?php

declare(strict_types=1);

namespace App\SecureNotes\Actions\HardwareKeys;

use App\SecureNotes\Crypto\Unlock\PasswordFido2Unlock;
use App\SecureNotes\Crypto\Unlock\PasswordUnlock;
use App\SecureNotes\Crypto\Unlock\UnlockRecords;
use App\SecureNotes\Enums\UnlockMethodType;
use App\SecureNotes\Exceptions\HardwareKeyUnavailable;
use App\SecureNotes\Exceptions\InvalidCredentials;
use InvalidArgumentException;

final readonly class RemoveHardwareKey
{
    public function __construct(
        private PasswordFido2Unlock $passwordAndKey,
        private PasswordUnlock $password
    ) {}

    /**
     * Removes one key. With password OR key that is just forgetting the key. With password AND key
     * it goes back to password only, so the password is asked again and checked with the
     * key (one touch).
     *
     * @throws InvalidCredentials
     * @throws HardwareKeyUnavailable
     */
    public function execute(UnlockRecords $records, string $keyId, ?string $password = null): void
    {
        $encryption = $records->encryption();
        $masterKey = $records->masterKey();
        $record = $encryption->record($keyId);
        throw_if($record === null || ! (UnlockMethodType::tryFrom((string) $record['type'])?->usesHardware() ?? false), InvalidArgumentException::class, 'Hardware key not found.');

        if ($record['type'] === UnlockMethodType::PasswordFido2->value) {
            $verified = $this->passwordAndKey->unwrapWithSecret($record, (string) $password, $encryption->kdf);
            if ($verified === null || ! hash_equals($masterKey, $verified['master_key'])) {
                throw InvalidCredentials::make();
            }

            sodium_memzero($verified['secret']);
            $encryption = $encryption
                ->withoutRecord($keyId)
                ->withRecord(UnlockMethodType::Password, $this->password->enroll((string) $password, $masterKey, $encryption->kdf));
        } else {
            $encryption = $encryption->withoutRecord($keyId);
        }

        $records->save($encryption);
    }
}
