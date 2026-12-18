<?php

declare(strict_types=1);

namespace App\SecureNotes\Data;

/**
 * A container's master key, sealed to the keyring's public key. Only the unlocked keyring can open it.
 */
final readonly class KeyringSeal
{
    /**
     * @param  string  $sealedMasterKey  base64 of the sealed box
     */
    public function __construct(
        public string $keyringId,
        public string $sealedMasterKey,
    ) {}

    /**
     * @param  array{keyring_id: string, sealed_master_key: string}  $data
     */
    public static function fromArray(array $data): self
    {
        return new self((string) $data['keyring_id'], (string) $data['sealed_master_key']);
    }

    /**
     * @return array{keyring_id: string, sealed_master_key: string}
     */
    public function toArray(): array
    {
        return ['keyring_id' => $this->keyringId, 'sealed_master_key' => $this->sealedMasterKey];
    }
}
