<?php

declare(strict_types=1);

namespace App\SecureNotes\Crypto\Vault;

/**
 * Where a project's items (notes now, memories later) are stored, plain or encrypted.
 */
interface Vault
{
    public function read(string $id): ?string;

    public function write(string $id, string $content): void;

    public function delete(string $id): void;

    /**
     * @return list<string>
     */
    public function ids(): array;

    /**
     * A short value that changes when anything in the vault changes, for noticing edits made by another
     * process without reading any content.
     */
    public function version(): string;
}
