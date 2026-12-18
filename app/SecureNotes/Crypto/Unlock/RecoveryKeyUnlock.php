<?php

declare(strict_types=1);

namespace App\SecureNotes\Crypto\Unlock;

use App\SecureNotes\Crypto\CryptoService;
use App\SecureNotes\Data\KdfParams;
use App\SecureNotes\Enums\UnlockMethodType;
use InvalidArgumentException;

final readonly class RecoveryKeyUnlock implements UnlockMethod
{
    public function __construct(private CryptoService $crypto) {}

    public function type(): UnlockMethodType
    {
        return UnlockMethodType::Recovery;
    }

    /**
     * @return array<string, mixed> the record to store
     */
    public function enroll(string $recoveryKey, string $masterKey): array
    {
        $raw = $this->crypto->parseRecoveryKey($recoveryKey) ?? throw new InvalidArgumentException('Invalid recovery key.');

        return ['wrapped' => $this->crypto->wrapMasterKey($masterKey, $this->crypto->deriveFromRecoveryKey($raw))];
    }

    public function unwrap(array $record, UnlockCredentials $credentials, KdfParams $kdf): ?string
    {
        $raw = $credentials->typed === null ? null : $this->crypto->parseRecoveryKey($credentials->typed);
        if ($raw === null) {
            return null;
        }

        return $this->crypto->unwrapMasterKey((string) ($record['wrapped'] ?? ''), $this->crypto->deriveFromRecoveryKey($raw));
    }
}
