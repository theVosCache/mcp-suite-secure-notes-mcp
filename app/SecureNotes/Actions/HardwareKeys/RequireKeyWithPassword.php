<?php

declare(strict_types=1);

namespace App\SecureNotes\Actions\HardwareKeys;

use App\SecureNotes\Crypto\Unlock\PasswordFido2Unlock;
use App\SecureNotes\Crypto\Unlock\PasswordUnlock;
use App\SecureNotes\Crypto\Unlock\UnlockCredentials;
use App\SecureNotes\Crypto\Unlock\UnlockRecords;
use App\SecureNotes\Enums\UnlockMethodType;
use App\SecureNotes\Enums\UnlockPolicy;
use App\SecureNotes\Exceptions\HardwareKeyUnavailable;
use App\SecureNotes\Exceptions\InvalidCredentials;
use InvalidArgumentException;

final readonly class RequireKeyWithPassword
{
    public function __construct(
        private PasswordUnlock $password,
        private PasswordFido2Unlock $passwordAndKey,
        private AddHardwareKey $labels
    ) {}

    /**
     * Password AND key: from now on it opens only with both (or the recovery key).
     * The password is asked again because it goes into the key. A key that is already set up (password
     * OR key) is reused, and every standalone key is removed afterwards, since it would let a key open
     * it alone. Without an existing key a new credential is created.
     *
     * @param  string  $label  name for the key; empty keeps the name of an existing key
     *
     * @throws InvalidCredentials
     * @throws HardwareKeyUnavailable
     */
    public function execute(UnlockRecords $records, string $password, string $label, bool $userVerification): void
    {
        $encryption = $records->encryption();
        $masterKey = $records->masterKey();
        throw_if($encryption->policy() === UnlockPolicy::PasswordAndKey, InvalidArgumentException::class, 'It already needs password AND key.');

        $current = $this->password->unwrap($encryption->records(UnlockMethodType::Password)[0], UnlockCredentials::typed($password), $encryption->kdf);
        if ($current === null || ! hash_equals($masterKey, $current)) {
            throw InvalidCredentials::make();
        }

        $existing = $encryption->records(UnlockMethodType::Fido2)[0] ?? null;
        $record = $existing === null
            ? $this->passwordAndKey->enroll($password, $this->labels->validLabel($label), $userVerification, $masterKey, $encryption->kdf)
            : $this->passwordAndKey->enrollExisting($password, $existing, trim($label) === '' ? (string) ($existing['label'] ?? 'Hardware key') : $this->labels->validLabel($label), $masterKey, $encryption->kdf);

        $encryption = $encryption
            ->withoutType(UnlockMethodType::Password)
            ->withoutType(UnlockMethodType::Fido2)
            ->withRecord(UnlockMethodType::PasswordFido2, $record);

        $records->save($encryption);
    }
}
