<?php

declare(strict_types=1);

namespace App\SecureNotes\Actions\HardwareKeys;

use App\SecureNotes\Crypto\Unlock\Fido2Unlock;
use App\SecureNotes\Crypto\Unlock\PasswordFido2Unlock;
use App\SecureNotes\Crypto\Unlock\PasswordUnlock;
use App\SecureNotes\Crypto\Unlock\UnlockRecords;
use App\SecureNotes\Enums\UnlockMethodType;
use App\SecureNotes\Enums\UnlockPolicy;
use App\SecureNotes\Exceptions\HardwareKeyUnavailable;
use App\SecureNotes\Exceptions\InvalidCredentials;
use InvalidArgumentException;

final readonly class AllowKeyOrPassword
{
    public function __construct(
        private PasswordFido2Unlock $passwordAndKey,
        private PasswordUnlock $password,
        private Fido2Unlock $fido2
    ) {}

    /**
     * Password OR key: the key and the password can each open it again. The password is
     * asked and checked together with the key (one touch), and that same touch gives the secret
     * needed for the standalone key record.
     *
     * @throws InvalidCredentials
     * @throws HardwareKeyUnavailable
     */
    public function execute(UnlockRecords $records, string $password): void
    {
        $encryption = $records->encryption();
        $masterKey = $records->masterKey();
        throw_if($encryption->policy() !== UnlockPolicy::PasswordAndKey, InvalidArgumentException::class, 'It does not need password AND key.');

        $record = $encryption->records(UnlockMethodType::PasswordFido2)[0];
        $verified = $this->passwordAndKey->unwrapWithSecret($record, $password, $encryption->kdf);
        if ($verified === null || ! hash_equals($masterKey, $verified['master_key'])) {
            throw InvalidCredentials::make();
        }

        $encryption = $encryption
            ->withoutType(UnlockMethodType::PasswordFido2)
            ->withRecord(UnlockMethodType::Password, $this->password->enroll($password, $masterKey, $encryption->kdf))
            ->withRecord(UnlockMethodType::Fido2, $this->fido2->recordFromSecret($record, $verified['secret'], $masterKey));
        sodium_memzero($verified['secret']);

        $records->save($encryption);
    }
}
