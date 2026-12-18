<?php

declare(strict_types=1);

namespace App\SecureNotes\Data;

/**
 * keyring.json: the unlock records of the keyring's master key, and the keypair that containers are sealed to.
 * The master key only protects the keypair's secret half; it never encrypts items.
 */
final readonly class KeyringConfig
{
    public const int VERSION = 2;

    public function __construct(
        public string $id,
        public string $createdAt,
        public EncryptionConfig $encryption,
        public Keypair $keypair,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            id: (string) $data['id'],
            createdAt: (string) $data['created_at'],
            encryption: EncryptionConfig::fromArray($data['encryption']),
            keypair: Keypair::fromArray($data['keypair']),
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'version' => self::VERSION,
            'id' => $this->id,
            'created_at' => $this->createdAt,
            'encryption' => $this->encryption->toArray(),
            'keypair' => $this->keypair->toArray(),
        ];
    }

    public function withEncryption(EncryptionConfig $encryption): self
    {
        return new self($this->id, $this->createdAt, $encryption, $this->keypair);
    }
}
