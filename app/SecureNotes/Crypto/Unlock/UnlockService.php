<?php

declare(strict_types=1);

namespace App\SecureNotes\Crypto\Unlock;

use App\SecureNotes\Data\EncryptionConfig;
use App\SecureNotes\Enums\UnlockMethodType;
use App\SecureNotes\Exceptions\HardwareKeyUnavailable;
use App\SecureNotes\Exceptions\InvalidCredentials;

final class UnlockService
{
    /**
     * @var array<string, UnlockMethod>
     */
    private array $methods = [];

    public function __construct(
        PasswordUnlock $password,
        RecoveryKeyUnlock $recovery,
        Fido2Unlock $fido2,
        PasswordFido2Unlock $passwordFido2,
    ) {
        foreach ([$password, $recovery, $fido2, $passwordFido2] as $method) {
            $this->methods[$method->type()->value] = $method;
        }
    }

    /**
     * Try the offered credentials against every stored method. Methods that need no hardware go
     * first, so a typed password or recovery key never makes the user wait for a touch it does
     * not need. Once a key refuses the PIN, no other record that wants it is tried: a key allows only a few wrong PINs.
     *
     * @throws InvalidCredentials
     * @throws HardwareKeyUnavailable when a key was needed but could not be used and nothing else worked
     */
    public function unlock(EncryptionConfig $encryption, UnlockCredentials $credentials): string
    {
        return $this->unlockWithType($encryption, $credentials)[0];
    }

    /**
     * Same as unlock(), and also says which method opened it.
     *
     * @return array{0: string, 1: UnlockMethodType} the master key and the method that unwrapped it
     *
     * @throws InvalidCredentials
     * @throws HardwareKeyUnavailable
     */
    public function unlockWithType(EncryptionConfig $encryption, UnlockCredentials $credentials): array
    {
        $records = $encryption->unlock;
        usort($records, fn (array $a, array $b): int => $this->usesHardware($a) <=> $this->usesHardware($b));

        $hardwareError = null;
        foreach ($records as $record) {
            $type = UnlockMethodType::tryFrom((string) ($record['type'] ?? ''));
            if ($type === null || ! isset($this->methods[$type->value])) {
                continue;
            }
            if ($hardwareError?->pinRefused && ($record['uv'] ?? false)) {
                continue;
            }

            try {
                $masterKey = $this->methods[$type->value]->unwrap($record, $credentials, $encryption->kdf);
            } catch (HardwareKeyUnavailable $exception) {
                $hardwareError = $hardwareError?->pinRefused ? $hardwareError : $exception;

                continue;
            }

            if ($masterKey !== null) {
                return [$masterKey, $type];
            }
        }

        throw $hardwareError ?? InvalidCredentials::make();
    }

    /**
     * @param  array<string, mixed>  $record
     */
    private function usesHardware(array $record): int
    {
        return (int) (UnlockMethodType::tryFrom((string) ($record['type'] ?? ''))?->usesHardware() ?? false);
    }
}
