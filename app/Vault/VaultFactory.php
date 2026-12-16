<?php

declare(strict_types=1);

namespace App\Vault;

use App\Containers\ContainerPaths;
use App\Crypto\CryptoService;
use App\Data\ContainerConfig;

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
