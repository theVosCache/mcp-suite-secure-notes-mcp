<?php

declare(strict_types=1);

namespace App\SecureNotes\Crypto;

use App\SecureNotes\Data\KdfParams;
use App\SecureNotes\Exceptions\DecryptionFailed;
use Throwable;

/**
 * Thin wrapper around libsodium. Nothing custom: Argon2id for passwords,
 * XChaCha20-Poly1305 (authenticated) for everything that is encrypted.
 */
final class CryptoService
{
    private const string MASTER_KEY_CONTEXT = 'securenotes-master-key-v1';

    private const string RECOVERY_KDF_KEY = 'securenotes-recovery-v1';

    private const string HARDWARE_KEY_CONTEXT = 'securenotes-fido2-v1';

    private const string COMBINED_KEY_CONTEXT = 'securenotes-password-and-fido2-v1';

    private const string KEYPAIR_SECRET_CONTEXT = 'securenotes-keypair-secret-v1';

    public function randomKey(): string
    {
        return random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES);
    }

    public function randomSalt(): string
    {
        return random_bytes(SODIUM_CRYPTO_PWHASH_SALTBYTES);
    }

    public function deriveFromPassword(string $password, string $salt, KdfParams $kdf): string
    {
        return sodium_crypto_pwhash(
            SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES,
            $password,
            $salt,
            $kdf->ops,
            $kdf->mem,
            SODIUM_CRYPTO_PWHASH_ALG_ARGON2ID13,
        );
    }

    /**
     * The recovery key is already random, so a keyed hash is enough to turn it into a wrap key.
     */
    public function deriveFromRecoveryKey(string $rawRecoveryKey): string
    {
        return sodium_crypto_generichash($rawRecoveryKey, self::RECOVERY_KDF_KEY, SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES);
    }

    /**
     * The 32-byte secret a hardware key returns for a salt becomes the wrap key (password OR key).
     */
    public function deriveFromHardwareSecret(string $secret): string
    {
        return hash_hkdf('sha256', $secret, SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES, self::HARDWARE_KEY_CONTEXT);
    }

    /**
     * Password AND key: both secrets go into the wrap key, so neither alone can open the project.
     */
    public function deriveCombined(string $passwordKey, string $hardwareSecret): string
    {
        return hash_hkdf('sha256', $passwordKey.$hardwareSecret, SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES, self::COMBINED_KEY_CONTEXT);
    }

    /**
     * Returns nonce + ciphertext. The associated data binds the ciphertext to where it is stored.
     */
    public function encrypt(string $plaintext, string $key, string $associatedData = ''): string
    {
        $nonce = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);

        return $nonce.sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($plaintext, $associatedData, $nonce, $key);
    }

    /**
     * @throws DecryptionFailed
     */
    public function decrypt(string $blob, string $key, string $associatedData = ''): string
    {
        $nonceLength = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES;
        if (strlen($blob) <= $nonceLength + SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_ABYTES - 1) {
            throw DecryptionFailed::make();
        }

        try {
            $plaintext = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(
                substr($blob, $nonceLength),
                $associatedData,
                substr($blob, 0, $nonceLength),
                $key,
            );
        } catch (Throwable) {
            throw DecryptionFailed::make();
        }

        if ($plaintext === false) {
            throw DecryptionFailed::make();
        }

        return $plaintext;
    }

    public function wrapMasterKey(string $masterKey, string $wrapKey): string
    {
        return base64_encode($this->encrypt($masterKey, $wrapKey, self::MASTER_KEY_CONTEXT));
    }

    /**
     * A wrong wrap key fails authentication, so no separate password check is needed.
     */
    public function unwrapMasterKey(string $wrapped, string $wrapKey): ?string
    {
        $blob = base64_decode($wrapped, true);
        if ($blob === false) {
            return null;
        }

        try {
            return $this->decrypt($blob, $wrapKey, self::MASTER_KEY_CONTEXT);
        } catch (DecryptionFailed) {
            return null;
        }
    }

    /**
     * Returns the raw key and a human-friendly form: 8 groups of 8 hex characters.
     *
     * @return array{raw: string, display: string}
     */
    public function generateRecoveryKey(): array
    {
        $raw = random_bytes(32);

        return ['raw' => $raw, 'display' => implode('-', str_split(strtoupper(bin2hex($raw)), 8))];
    }

    public function parseRecoveryKey(string $input): ?string
    {
        $hex = strtolower(preg_replace('/[\s-]+/', '', $input) ?? '');
        if (strlen($hex) !== 64 || ! ctype_xdigit($hex)) {
            return null;
        }

        $raw = hex2bin($hex);

        return $raw === false ? null : $raw;
    }

    /**
     * A keypair for sealed boxes: anyone with the public key can encrypt something that only the
     * secret key can open.
     *
     * @return array{public: string, secret: string}
     */
    public function generateKeypair(): array
    {
        $keypair = sodium_crypto_box_keypair();

        return ['public' => sodium_crypto_box_publickey($keypair), 'secret' => sodium_crypto_box_secretkey($keypair)];
    }

    /**
     * The public half that belongs to a secret half: a stored public key is checked against it.
     */
    public function publicKeyFromSecret(string $secretKey): string
    {
        return sodium_crypto_box_publickey_from_secretkey($secretKey);
    }

    public function seal(string $message, string $publicKey): string
    {
        return sodium_crypto_box_seal($message, $publicKey);
    }

    public function unseal(string $sealed, string $publicKey, string $secretKey): ?string
    {
        try {
            $message = sodium_crypto_box_seal_open($sealed, sodium_crypto_box_keypair_from_secretkey_and_publickey($secretKey, $publicKey));
        } catch (Throwable) {
            return null;
        }

        return $message === false ? null : $message;
    }

    /**
     * The secret half of a keypair is stored encrypted with the container's master key.
     */
    public function encryptKeypairSecret(string $secretKey, string $masterKey): string
    {
        return base64_encode($this->encrypt($secretKey, $masterKey, self::KEYPAIR_SECRET_CONTEXT));
    }

    public function decryptKeypairSecret(string $stored, string $masterKey): ?string
    {
        $blob = base64_decode($stored, true);
        if ($blob === false) {
            return null;
        }

        try {
            return $this->decrypt($blob, $masterKey, self::KEYPAIR_SECRET_CONTEXT);
        } catch (DecryptionFailed) {
            return null;
        }
    }

    /**
     * Overwrite a secret in memory; sodium_memzero leaves the variable null.
     *
     * @param-out null $secret
     */
    public function wipe(?string &$secret): void
    {
        if ($secret !== null) {
            sodium_memzero($secret);
        }
    }
}
