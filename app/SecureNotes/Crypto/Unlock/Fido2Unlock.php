<?php

declare(strict_types=1);

namespace App\SecureNotes\Crypto\Unlock;

use App\SecureNotes\Crypto\CryptoService;
use App\SecureNotes\Data\KdfParams;
use App\SecureNotes\Enums\UnlockMethodType;

/**
 * A hardware key that opens the keyring or a container on its own (password OR key).
 */
final readonly class Fido2Unlock implements UnlockMethod
{
    public function __construct(
        private CryptoService $crypto,
        private HardwareKeys $keys,
    ) {}

    public function type(): UnlockMethodType
    {
        return UnlockMethodType::Fido2;
    }

    /**
     * @return array<string, mixed> the record to store
     */
    public function enroll(string $label, bool $userVerification, string $masterKey): array
    {
        $key = $this->keys->enroll($userVerification);
        $wrapKey = $this->crypto->deriveFromHardwareSecret($key['secret']);
        $this->crypto->wipe($key['secret']);

        return [
            'id' => bin2hex(random_bytes(4)),
            'label' => $label,
            'credential_id' => $key['credential_id'],
            'rp_id' => $key['rp_id'],
            'salt' => $key['salt'],
            'uv' => $key['uv'],
            'wrapped' => $this->crypto->wrapMasterKey($masterKey, $wrapKey),
        ];
    }

    /**
     * A record for a key whose secret is already known, as when switching from password AND key.
     *
     * @param  array<string, mixed>  $keyRecord  credential_id, rp_id, salt, uv and label of the key
     * @return array<string, mixed>
     */
    public function recordFromSecret(array $keyRecord, string $secret, string $masterKey): array
    {
        return [
            'id' => bin2hex(random_bytes(4)),
            'label' => $keyRecord['label'] ?? 'Hardware key',
            'credential_id' => $keyRecord['credential_id'],
            'rp_id' => $keyRecord['rp_id'],
            'salt' => $keyRecord['salt'],
            'uv' => $keyRecord['uv'],
            'wrapped' => $this->crypto->wrapMasterKey($masterKey, $this->crypto->deriveFromHardwareSecret($secret)),
        ];
    }

    public function unwrap(array $record, UnlockCredentials $credentials, KdfParams $kdf): ?string
    {
        if (! $credentials->hardware) {
            return null;
        }

        $secret = $this->keys->secretFor($record);
        $masterKey = $this->crypto->unwrapMasterKey((string) ($record['wrapped'] ?? ''), $this->crypto->deriveFromHardwareSecret($secret));
        $this->crypto->wipe($secret);

        return $masterKey;
    }
}
