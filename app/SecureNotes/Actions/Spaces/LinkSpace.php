<?php

declare(strict_types=1);

namespace App\SecureNotes\Actions\Spaces;

use App\SecureNotes\Containers\ContainerStore;
use App\SecureNotes\Data\ContainerConfig;
use App\SecureNotes\Data\SpaceLink;
use App\SecureNotes\Enums\LinkMode;
use InvalidArgumentException;

final readonly class LinkSpace
{
    public function __construct(private ContainerStore $store) {}

    /**
     * Give a project access to a space. The link is a record in space.json and carries no key: the space opens by
     * its own protection. Read is the default, because a project that writes puts text that every other linked
     * project, and its AIs, will read.
     *
     * @throws InvalidArgumentException
     */
    public function execute(ContainerConfig $project, ContainerConfig $space, LinkMode $mode = LinkMode::Read): ContainerConfig
    {
        throw_if($project->isSpace(), InvalidArgumentException::class, 'A space cannot be linked to a space.');

        if (! $space->isSpace()) {
            throw new InvalidArgumentException("'{$space->name}' is not a space.");
        }

        // Another viewer may have changed the links since this config was read.
        $space = $this->store->find($space->slug, $space->kind) ?? throw new InvalidArgumentException("Space '{$space->name}' no longer exists.");

        if ($space->linkFor($project->id) !== null) {
            throw new InvalidArgumentException("'{$project->name}' is already linked to '{$space->name}'.");
        }

        $updated = $space->withLinks([...$space->links, new SpaceLink($project->id, $mode, now()->toIso8601String())]);
        $this->store->save($updated, writeLinks: true);

        return $updated;
    }
}
