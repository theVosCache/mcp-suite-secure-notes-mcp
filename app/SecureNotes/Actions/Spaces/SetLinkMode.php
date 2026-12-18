<?php

declare(strict_types=1);

namespace App\SecureNotes\Actions\Spaces;

use App\SecureNotes\Containers\ContainerStore;
use App\SecureNotes\Data\ContainerConfig;
use App\SecureNotes\Data\SpaceLink;
use App\SecureNotes\Enums\LinkMode;
use InvalidArgumentException;

final readonly class SetLinkMode
{
    public function __construct(private ContainerStore $store) {}

    /**
     * @throws InvalidArgumentException when the project is not linked to the space
     */
    public function execute(ContainerConfig $project, ContainerConfig $space, LinkMode $mode): ContainerConfig
    {
        $space = $this->store->find($space->slug, $space->kind) ?? throw new InvalidArgumentException("Space '{$space->name}' no longer exists.");

        if ($space->linkFor($project->id) === null) {
            throw new InvalidArgumentException("'{$project->name}' is not linked to '{$space->name}'.");
        }

        $updated = $space->withLinks(array_map(
            fn (SpaceLink $link): SpaceLink => $link->projectId === $project->id ? $link->withMode($mode) : $link,
            $space->links,
        ));
        $this->store->save($updated, writeLinks: true);

        return $updated;
    }
}
