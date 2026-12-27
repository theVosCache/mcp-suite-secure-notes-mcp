<?php

declare(strict_types=1);

namespace App\SecureNotes\Containers;

use App\SecureNotes\Crypto\Vault\ItemId;
use App\SecureNotes\Data\ContainerConfig;

/**
 * How many items a container has and when it last changed, from file names and dates only. Never reads or decrypts an
 * item, so it works on a locked container (and tells only what is visible on the disk anyway). A folder it cannot read
 * counts as empty: one bad container must not hide the others.
 */
final readonly class ContainerActivity
{
    public function __construct(private ContainerPaths $paths) {}

    /**
     * @return array{items: int, changed_at: string|null}
     */
    public function of(ContainerConfig $config): array
    {
        clearstatcache();
        $vault = $this->paths->vault($config->slug, $config->vaultGeneration, $config->kind);
        $items = 0;
        $latest = (int) @filemtime($this->paths->config($config->slug, $config->kind));

        foreach (is_dir($vault) ? (@scandir($vault) ?: []) : [] as $entry) {
            if (ItemId::isValid($entry)) {
                $items++;
                $latest = max($latest, (int) @filemtime($vault.DIRECTORY_SEPARATOR.$entry));
            }
        }

        return ['items' => $items, 'changed_at' => $latest > 0 ? gmdate('Y-m-d\TH:i:s\Z', $latest) : null];
    }
}
