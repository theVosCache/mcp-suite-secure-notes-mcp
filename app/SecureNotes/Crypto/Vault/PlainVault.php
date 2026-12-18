<?php

declare(strict_types=1);

namespace App\SecureNotes\Crypto\Vault;

use TheVosCache\McpSuite\Common\Support\AtomicFile;

final readonly class PlainVault implements Vault
{
    use StoresItemFiles;

    public function __construct(private string $directory) {}

    public function read(string $id): ?string
    {
        ItemId::assertValid($id);

        $path = $this->path($id);
        if (! is_file($path)) {
            return null;
        }

        $contents = file_get_contents($path);

        return $contents === false ? null : $contents;
    }

    public function write(string $id, string $content): void
    {
        ItemId::assertValid($id);

        AtomicFile::write($this->path($id), $content);
    }
}
