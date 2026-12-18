<?php

declare(strict_types=1);

namespace App\SecureNotes\Data;

/**
 * The X25519 keypair of the keyring or of an encrypted container. The public half is plain, so anything can be
 * sealed to it without unlocking anything; the secret half is encrypted with the owner's master key.
 */
final readonly class Keypair
{
    /**
     * @param  string  $public  base64
     * @param  string  $sealedSecret  base64, encrypted with the owner's master key
     */
    public function __construct(
        public string $public,
        public string $sealedSecret,
    ) {}

    /**
     * @param  array{public: string, sealed_secret: string}  $data
     */
    public static function fromArray(array $data): self
    {
        return new self((string) $data['public'], (string) $data['sealed_secret']);
    }

    /**
     * @return array{public: string, sealed_secret: string}
     */
    public function toArray(): array
    {
        return ['public' => $this->public, 'sealed_secret' => $this->sealedSecret];
    }

    /**
     * The raw public key, or null when the stored value is damaged.
     */
    public function publicKey(): ?string
    {
        $raw = base64_decode($this->public, true);

        return $raw === false || strlen($raw) !== SODIUM_CRYPTO_BOX_PUBLICKEYBYTES ? null : $raw;
    }
}
