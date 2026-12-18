<?php

declare(strict_types=1);

namespace App\SecureNotes\Crypto\Vault;

use App\SecureNotes\Containers\ContainerPaths;
use App\SecureNotes\Crypto\CryptoService;
use App\SecureNotes\Data\ContainerConfig;

final readonly class VaultFactory
{
    public function __construct(
        private ContainerPaths $paths,
        private CryptoService $crypto,
    ) {}

    public function open(ContainerConfig $config, ?string $masterKey, ?int $generation = null): Vault
    {
        $directory = $this->paths->vault($config->slug, $generation ?? $config->vaultGeneration, $config->kind);

        return $masterKey === null
            ? new PlainVault($directory)
            : new EncryptedVault($directory, $masterKey, $this->crypto);
    }
}
