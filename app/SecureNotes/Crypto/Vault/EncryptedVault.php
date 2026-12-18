<?php

declare(strict_types=1);

namespace App\SecureNotes\Crypto\Vault;

use App\SecureNotes\Crypto\CryptoService;
use App\SecureNotes\Exceptions\DecryptionFailed;
use App\SecureNotes\Exceptions\SessionLocked;
use TheVosCache\McpSuite\Common\Support\AtomicFile;

/**
 * Same layout as PlainVault, but each file is "SNV1" + nonce + ciphertext. The item id is
 * authenticated data, so a file copied under another id fails to decrypt.
 *
 * It keeps its own copy of the master key (PHP copies a string when another holder wipes its own), so locking or
 * closing a session wipes this copy too (wipe()); after that it refuses everything, like LockedVault: read, write,
 * delete, ids and version all throw SessionLocked, so a kept reference can neither read nor change the notes.
 */
final class EncryptedVault implements Vault
{
    use StoresItemFiles {
        delete as private deleteFile;
        ids as private fileIds;
        version as private fileVersion;
    }

    private const string MAGIC = 'SNV1';

    private ?string $key;

    public function __construct(
        private readonly string $directory,
        string $key,
        private readonly CryptoService $crypto,
    ) {
        $this->key = $key;
    }

    /**
     * Overwrite this vault's copy of the key; every read and write is refused after it.
     */
    public function wipe(): void
    {
        $this->crypto->wipe($this->key);
        $this->key = null;
    }

    public function isWiped(): bool
    {
        return $this->key === null;
    }

    public function read(string $id): ?string
    {
        $key = $this->key();
        ItemId::assertValid($id);

        $path = $this->path($id);
        if (! is_file($path)) {
            return null;
        }

        $contents = file_get_contents($path);
        if ($contents === false || ! str_starts_with($contents, self::MAGIC)) {
            throw DecryptionFailed::make();
        }

        return $this->crypto->decrypt(substr($contents, strlen(self::MAGIC)), $key, $id);
    }

    public function delete(string $id): void
    {
        $this->key();
        $this->deleteFile($id);
    }

    /**
     * @return list<string>
     */
    public function ids(): array
    {
        $this->key();

        return $this->fileIds();
    }

    public function version(): string
    {
        $this->key();

        return $this->fileVersion();
    }

    public function write(string $id, string $content): void
    {
        ItemId::assertValid($id);

        AtomicFile::write($this->path($id), self::MAGIC.$this->crypto->encrypt($content, $this->key(), $id));
    }

    private function key(): string
    {
        return $this->key ?? throw SessionLocked::make();
    }
}
