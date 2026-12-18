<?php

declare(strict_types=1);

namespace App\SecureNotes\Data;

final readonly class KdfParams
{
    public function __construct(
        public int $ops,
        public int $mem,
    ) {}

    public static function fromConfig(): self
    {
        return new self((int) config('securenotes.kdf.ops'), (int) config('securenotes.kdf.mem'));
    }

    /**
     * @param  array{ops: int, mem: int}  $data
     */
    public static function fromArray(array $data): self
    {
        return new self((int) $data['ops'], (int) $data['mem']);
    }

    /**
     * @return array{ops: int, mem: int}
     */
    public function toArray(): array
    {
        return ['ops' => $this->ops, 'mem' => $this->mem];
    }
}
