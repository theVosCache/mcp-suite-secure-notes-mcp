<?php

declare(strict_types=1);

namespace App\SecureNotes\Actions\Spaces;

use App\SecureNotes\Containers\ContainerStore;
use App\SecureNotes\Data\ContainerConfig;
use App\SecureNotes\Data\SpaceLink;
use InvalidArgumentException;

final readonly class UnlinkSpace
{
    public function __construct(private ContainerStore $store) {}

    /**
     * Take a project's access away. What the project already read stays known to it: without key rotation this is
     * not revocation.
     */
    public function execute(ContainerConfig $project, ContainerConfig $space): ContainerConfig
    {
        $space = $this->store->find($space->slug, $space->kind) ?? throw new InvalidArgumentException("Space '{$space->name}' no longer exists.");

        $updated = $space->withLinks(array_values(array_filter($space->links, fn (SpaceLink $link): bool => $link->projectId !== $project->id)));
        $this->store->save($updated, writeLinks: true);

        return $updated;
    }
}
