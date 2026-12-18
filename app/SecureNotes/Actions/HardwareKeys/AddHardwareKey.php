<?php

declare(strict_types=1);

namespace App\SecureNotes\Actions\HardwareKeys;

use App\SecureNotes\Crypto\Unlock\Fido2Unlock;
use App\SecureNotes\Crypto\Unlock\UnlockRecords;
use App\SecureNotes\Enums\UnlockMethodType;
use App\SecureNotes\Enums\UnlockPolicy;
use App\SecureNotes\Exceptions\HardwareKeyUnavailable;
use InvalidArgumentException;

final readonly class AddHardwareKey
{
    public const int MAX_LABEL = 40;

    public function __construct(
        private Fido2Unlock $fido2
    ) {}

    /**
     * Password OR key: the key can open it on its own, next to the password.
     * Needs the key's PIN once and two touches. Can be repeated for a spare key.
     *
     * @throws HardwareKeyUnavailable
     */
    public function execute(UnlockRecords $records, string $label, bool $userVerification): void
    {
        $encryption = $records->encryption();
        $masterKey = $records->masterKey();
        throw_if($encryption->policy() === UnlockPolicy::PasswordAndKey, InvalidArgumentException::class, 'It needs password AND key. Switch it to password OR key first, or use the recovery key as your spare.');

        $record = $this->fido2->enroll($this->validLabel($label), $userVerification, $masterKey);

        $records->save($encryption->withRecord(UnlockMethodType::Fido2, $record));
    }

    public function validLabel(string $label): string
    {
        $label = trim($label);
        if ($label === '') {
            return 'Hardware key';
        }

        throw_if(mb_strlen($label) > self::MAX_LABEL, InvalidArgumentException::class, 'Key name must not exceed '.self::MAX_LABEL.' characters.');

        return $label;
    }
}
