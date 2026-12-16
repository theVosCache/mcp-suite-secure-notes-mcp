<?php

declare(strict_types=1);

namespace App\Vault;

use InvalidArgumentException;

/**
 * A vault that reads and refuses every change. An access token opens a project, and the spaces it may only read,
 * through this, so a write that slipped past the routing still changes nothing.
 */
final readonly class ReadOnlyVault implements Vault
{
    public function __construct(
        private Vault $vault,
        private string $refusal,
    ) {}

    public function read(string $id): ?string
    {
        return $this->vault->read($id);
    }

    public function write(string $id, string $content): void
    {
        throw new InvalidArgumentException($this->refusal);
    }

    public function delete(string $id): void
    {
        throw new InvalidArgumentException($this->refusal);
    }

    public function ids(): array
    {
        return $this->vault->ids();
    }

    public function version(): string
    {
        return $this->vault->version();
    }
}
