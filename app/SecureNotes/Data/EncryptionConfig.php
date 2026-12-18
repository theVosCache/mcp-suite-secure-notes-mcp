<?php

declare(strict_types=1);

namespace App\SecureNotes\Data;

use App\SecureNotes\Enums\UnlockMethodType;
use App\SecureNotes\Enums\UnlockPolicy;

/**
 * How a master key (the keyring's, or that of a container with its own password) is wrapped. Every unlock method holds its own wrapped copy of the
 * same master key, so methods can be added or replaced without touching the vault.
 *
 * A record is identified by its "id". Password and recovery records use their type as id; hardware
 * keys get a random id, so there can be several.
 */
final readonly class EncryptionConfig
{
    /**
     * @param  list<array<string, mixed>>  $unlock
     */
    public function __construct(
        public KdfParams $kdf,
        public array $unlock,
    ) {}

    /**
     * @param  array{kdf: array{ops: int, mem: int}, unlock: list<array<string, mixed>>}  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(KdfParams::fromArray($data['kdf']), $data['unlock']);
    }

    /**
     * @return array{kdf: array{ops: int, mem: int}, unlock: list<array<string, mixed>>}
     */
    public function toArray(): array
    {
        return ['kdf' => $this->kdf->toArray(), 'unlock' => $this->unlock];
    }

    /**
     * Return a copy where the record with this id is replaced, or added. Without an "id" in the
     * record, the type name is the id.
     *
     * @param  array<string, mixed>  $record
     */
    public function withRecord(UnlockMethodType $type, array $record): self
    {
        $id = (string) ($record['id'] ?? $type->value);

        return new self($this->kdf, [
            ...array_values(array_filter($this->unlock, fn (array $existing): bool => self::idOf($existing) !== $id)),
            ['type' => $type->value, 'id' => $id] + $record,
        ]);
    }

    public function withoutRecord(string $id): self
    {
        return new self($this->kdf, array_values(array_filter($this->unlock, fn (array $existing): bool => self::idOf($existing) !== $id)));
    }

    public function withoutType(UnlockMethodType $type): self
    {
        return new self($this->kdf, array_values(array_filter($this->unlock, fn (array $existing): bool => ($existing['type'] ?? null) !== $type->value)));
    }

    public function withKdf(KdfParams $kdf): self
    {
        return new self($kdf, $this->unlock);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function records(UnlockMethodType $type): array
    {
        return array_values(array_filter($this->unlock, fn (array $record): bool => ($record['type'] ?? null) === $type->value));
    }

    /**
     * @return array<string, mixed>|null
     */
    public function record(string $id): ?array
    {
        foreach ($this->unlock as $record) {
            if (self::idOf($record) === $id) {
                return $record;
            }
        }

        return null;
    }

    public function has(UnlockMethodType $type): bool
    {
        return $this->records($type) !== [];
    }

    public function policy(): UnlockPolicy
    {
        return match (true) {
            $this->has(UnlockMethodType::PasswordFido2) => UnlockPolicy::PasswordAndKey,
            $this->has(UnlockMethodType::Fido2) => UnlockPolicy::PasswordOrKey,
            default => UnlockPolicy::PasswordOnly,
        };
    }

    /**
     * Records of hardware keys (either kind), for listing in the settings.
     *
     * @return list<array<string, mixed>>
     */
    public function keys(): array
    {
        return [...$this->records(UnlockMethodType::Fido2), ...$this->records(UnlockMethodType::PasswordFido2)];
    }

    /**
     * @return list<UnlockMethodType>
     */
    public function methods(): array
    {
        $types = [];
        foreach ($this->unlock as $record) {
            $type = UnlockMethodType::tryFrom((string) ($record['type'] ?? ''));
            if ($type !== null) {
                $types[] = $type;
            }
        }

        return $types;
    }

    /**
     * @param  array<string, mixed>  $record
     */
    public static function idOf(array $record): string
    {
        return (string) ($record['id'] ?? $record['type'] ?? '');
    }
}
