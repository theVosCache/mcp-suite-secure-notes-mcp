<?php

declare(strict_types=1);

namespace App\SecureNotes\Crypto\Vault;

use App\SecureNotes\Containers\ContainerPaths;
use App\SecureNotes\Containers\ContainerSession;
use App\SecureNotes\Containers\ContainerStore;
use App\SecureNotes\Data\ContainerConfig;
use RuntimeException;
use TheVosCache\McpSuite\Common\Support\AtomicFile;
use Throwable;

/**
 * Moves a container's items into a new vault generation under another key (or none).
 *
 * The new generation is written completely and read back first. The switch itself is one atomic rewrite of the
 * config, which points at the new generation and carries the new protection. Whatever happens before that rewrite
 * leaves the old vault untouched, and the old generation is deleted only after it.
 */
final readonly class VaultMigrator
{
    public function __construct(
        private ContainerStore $store,
        private ContainerPaths $paths,
        private VaultFactory $vaults,
    ) {}

    /**
     * @param  ContainerConfig  $target  the config with its new protection; the generation is set here
     * @param  string|null  $newMasterKey  the key of the new generation, or null for plain files
     */
    public function migrate(ContainerSession $session, ContainerConfig $target, ?string $newMasterKey): void
    {
        $current = $session->config();
        $generation = $current->vaultGeneration + 1;
        $vault = $this->vaults->open($current, $newMasterKey, $generation);
        $directory = $this->paths->vault($current->slug, $generation, $current->kind);

        try {
            AtomicFile::deleteDirectory($directory);
            AtomicFile::ensureDirectory($directory);

            foreach ($session->vault()->ids() as $id) {
                $content = $session->vault()->read($id) ?? throw new RuntimeException("Item {$id} disappeared during migration.");
                $vault->write($id, $content);
            }

            foreach ($session->vault()->ids() as $id) {
                throw_if($vault->read($id) !== $session->vault()->read($id), RuntimeException::class, "Item {$id} did not survive migration.");
            }
        } catch (Throwable $exception) {
            AtomicFile::deleteDirectory($directory);

            throw $exception;
        }

        $updated = $target->withProtection($target->protection, $target->keyring, $target->encryption, $target->keypair, $generation);
        $this->store->save($updated);

        $session->replace($updated, $vault, $newMasterKey);
        $this->store->pruneVaultGenerations($updated);
    }
}
