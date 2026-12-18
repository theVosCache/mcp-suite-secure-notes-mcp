<?php

declare(strict_types=1);

namespace App\SecureNotes\Crypto\Unlock;

use App\SecureNotes\Crypto\CryptoService;
use App\SecureNotes\Data\EncryptionConfig;
use App\SecureNotes\Data\KdfParams;
use App\SecureNotes\Enums\UnlockMethodType;
use App\SecureNotes\Enums\UnlockPolicy;
use App\SecureNotes\Exceptions\HardwareKeyUnavailable;
use InvalidArgumentException;

/**
 * Sets up and changes the unlock records of a master key: the keyring's, or that of a container with its own
 * password. Both get the same records, so both are handled here.
 */
final readonly class Credentials
{
    public const int MIN_PASSWORD_LENGTH = 8;

    public function __construct(
        private CryptoService $crypto,
        private PasswordUnlock $password,
        private RecoveryKeyUnlock $recovery,
        private PasswordFido2Unlock $passwordAndKey,
    ) {}

    /**
     * A new random master key, protected by the password and a new recovery key.
     *
     * @return array{encryption: EncryptionConfig, master_key: string, recovery_key: string} the recovery key in its
     *                                                                                       display form, to show once
     */
    public function enroll(string $password): array
    {
        self::assertPassword($password);

        $kdf = KdfParams::fromConfig();
        $masterKey = $this->crypto->randomKey();
        $recovery = $this->crypto->generateRecoveryKey();

        $encryption = (new EncryptionConfig($kdf, []))
            ->withRecord(UnlockMethodType::Password, $this->password->enroll($password, $masterKey, $kdf))
            ->withRecord(UnlockMethodType::Recovery, $this->recovery->enroll($recovery['display'], $masterKey));
        $this->crypto->wipe($recovery['raw']);

        return ['encryption' => $encryption, 'master_key' => $masterKey, 'recovery_key' => $recovery['display']];
    }

    /**
     * Only the password record changes: whatever the master key protects is not touched. Re-derives with the
     * current cost setting, so a password change also upgrades old settings. With password AND key the record
     * also holds the key's secret, so the key is touched once.
     *
     * @throws HardwareKeyUnavailable
     */
    public function changePassword(EncryptionConfig $encryption, string $masterKey, string $newPassword): EncryptionConfig
    {
        self::assertPassword($newPassword);

        $kdf = KdfParams::fromConfig();

        if ($encryption->policy() === UnlockPolicy::PasswordAndKey) {
            $current = $encryption->records(UnlockMethodType::PasswordFido2)[0];

            return $encryption->withKdf($kdf)->withRecord(UnlockMethodType::PasswordFido2, $this->passwordAndKey->rewrap($current, $newPassword, $masterKey, $kdf));
        }

        return $encryption->withKdf($kdf)->withRecord(UnlockMethodType::Password, $this->password->enroll($newPassword, $masterKey, $kdf));
    }

    public static function assertPassword(string $password): void
    {
        throw_if(mb_strlen($password) < self::MIN_PASSWORD_LENGTH, InvalidArgumentException::class, 'Password must be at least '.self::MIN_PASSWORD_LENGTH.' characters.');
    }
}
