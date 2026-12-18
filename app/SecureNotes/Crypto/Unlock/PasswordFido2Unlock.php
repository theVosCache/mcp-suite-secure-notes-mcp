<?php

declare(strict_types=1);

namespace App\SecureNotes\Crypto\Unlock;

use App\SecureNotes\Crypto\CryptoService;
use App\SecureNotes\Data\KdfParams;
use App\SecureNotes\Enums\UnlockMethodType;

/**
 * Password AND hardware key. The wrap key is derived from both, so neither opens it alone
 * (only the recovery key does). There is deliberately no way to check the password without the key:
 * that would let someone with the config file guess passwords without it.
 */
final readonly class PasswordFido2Unlock implements UnlockMethod
{
    public function __construct(
        private CryptoService $crypto,
        private HardwareKeys $keys,
    ) {}

    public function type(): UnlockMethodType
    {
        return UnlockMethodType::PasswordFido2;
    }

    /**
     * @return array<string, mixed> the record to store
     */
    public function enroll(string $password, string $label, bool $userVerification, string $masterKey, KdfParams $kdf): array
    {
        $key = $this->keys->enroll($userVerification);

        return $this->record($password, $key['secret'], [
            'label' => $label,
            'credential_id' => $key['credential_id'],
            'rp_id' => $key['rp_id'],
            'salt' => $key['salt'],
            'uv' => $key['uv'],
        ], $masterKey, $kdf);
    }

    /**
     * Use a key that is already enrolled (password OR key) instead of creating another credential on
     * it: one touch to read its secret, and some keys refuse a second new credential until replugged.
     *
     * @param  array<string, mixed>  $keyRecord  the standalone key record
     * @return array<string, mixed>
     */
    public function enrollExisting(string $password, array $keyRecord, string $label, string $masterKey, KdfParams $kdf): array
    {
        return $this->record($password, $this->keys->secretFor($keyRecord), ['label' => $label] + $keyRecord, $masterKey, $kdf);
    }

    /**
     * Same key, new password. Needs a touch to read the key's secret again.
     *
     * @param  array<string, mixed>  $record
     * @return array<string, mixed>
     */
    public function rewrap(array $record, string $newPassword, string $masterKey, KdfParams $kdf): array
    {
        return $this->record($newPassword, $this->keys->secretFor($record), $record, $masterKey, $kdf);
    }

    /**
     * @param  array<string, mixed>  $record
     * @return array{master_key: string, secret: string}|null null when the password is wrong
     */
    public function unwrapWithSecret(array $record, string $password, KdfParams $kdf): ?array
    {
        $passwordSalt = base64_decode((string) ($record['pw_salt'] ?? ''), true);
        if ($password === '' || $passwordSalt === false || strlen($passwordSalt) !== SODIUM_CRYPTO_PWHASH_SALTBYTES) {
            return null;
        }

        $secret = $this->keys->secretFor($record);
        $passwordKey = $this->crypto->deriveFromPassword($password, $passwordSalt, $kdf);
        $masterKey = $this->crypto->unwrapMasterKey((string) ($record['wrapped'] ?? ''), $this->crypto->deriveCombined($passwordKey, $secret));
        $this->crypto->wipe($passwordKey);

        if ($masterKey === null) {
            $this->crypto->wipe($secret);

            return null;
        }

        return ['master_key' => $masterKey, 'secret' => $secret];
    }

    public function unwrap(array $record, UnlockCredentials $credentials, KdfParams $kdf): ?string
    {
        if ($credentials->typed === null || $credentials->typed === '') {
            return null;
        }

        $result = $this->unwrapWithSecret($record, $credentials->typed, $kdf);
        if ($result === null) {
            return null;
        }

        $this->crypto->wipe($result['secret']);

        return $result['master_key'];
    }

    /**
     * @param  array<string, mixed>  $keyRecord
     * @return array<string, mixed>
     */
    private function record(string $password, string $secret, array $keyRecord, string $masterKey, KdfParams $kdf): array
    {
        $passwordSalt = $this->crypto->randomSalt();
        $passwordKey = $this->crypto->deriveFromPassword($password, $passwordSalt, $kdf);
        $wrapped = $this->crypto->wrapMasterKey($masterKey, $this->crypto->deriveCombined($passwordKey, $secret));
        $this->crypto->wipe($passwordKey);
        $this->crypto->wipe($secret);

        return [
            'id' => $keyRecord['id'] ?? bin2hex(random_bytes(4)),
            'label' => $keyRecord['label'] ?? 'Hardware key',
            'pw_salt' => base64_encode($passwordSalt),
            'credential_id' => $keyRecord['credential_id'],
            'rp_id' => $keyRecord['rp_id'],
            'salt' => $keyRecord['salt'],
            'uv' => $keyRecord['uv'],
            'wrapped' => $wrapped,
        ];
    }
}
