<?php

declare(strict_types=1);

namespace App\Vault;

use App\Crypto\CryptoService;
use App\Exceptions\DecryptionFailed;
use TheVosCache\McpSuite\Common\Support\AtomicFile;

/**
 * Same layout as PlainVault, but each file is "SNV1" + nonce + ciphertext. The item id is
 * authenticated data, so a file copied under another id fails to decrypt.
 */
final readonly class EncryptedVault implements Vault
{
    use StoresItemFiles;

    private const string MAGIC = 'SNV1';

    public function __construct(
        private string $directory,
        private string $key,
        private CryptoService $crypto,
    ) {}

    public function read(string $id): ?string
    {
        ItemId::assertValid($id);

        $path = $this->path($id);
        if (! is_file($path)) {
            return null;
        }

        $contents = file_get_contents($path);
        if ($contents === false || ! str_starts_with($contents, self::MAGIC)) {
            throw DecryptionFailed::make();
        }

        return $this->crypto->decrypt(substr($contents, strlen(self::MAGIC)), $this->key, $id);
    }

    public function write(string $id, string $content): void
    {
        ItemId::assertValid($id);

        AtomicFile::write($this->path($id), self::MAGIC.$this->crypto->encrypt($content, $this->key, $id));
    }
}
