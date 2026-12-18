<?php

declare(strict_types=1);

namespace App\SecureNotes\Crypto\Unlock;

use App\SecureNotes\Crypto\CryptoService;
use App\SecureNotes\Data\KdfParams;
use App\SecureNotes\Enums\UnlockMethodType;

final readonly class PasswordUnlock implements UnlockMethod
{
    public function __construct(private CryptoService $crypto) {}

    public function type(): UnlockMethodType
    {
        return UnlockMethodType::Password;
    }

    /**
     * @return array<string, mixed> the record to store
     */
    public function enroll(string $password, string $masterKey, KdfParams $kdf): array
    {
        $salt = $this->crypto->randomSalt();
        $wrapKey = $this->crypto->deriveFromPassword($password, $salt, $kdf);

        return [
            'salt' => base64_encode($salt),
            'wrapped' => $this->crypto->wrapMasterKey($masterKey, $wrapKey),
        ];
    }

    public function unwrap(array $record, UnlockCredentials $credentials, KdfParams $kdf): ?string
    {
        $salt = base64_decode((string) ($record['salt'] ?? ''), true);
        if ($credentials->typed === null || $credentials->typed === '' || $salt === false || strlen($salt) !== SODIUM_CRYPTO_PWHASH_SALTBYTES) {
            return null;
        }

        $wrapKey = $this->crypto->deriveFromPassword($credentials->typed, $salt, $kdf);

        return $this->crypto->unwrapMasterKey((string) ($record['wrapped'] ?? ''), $wrapKey);
    }
}
