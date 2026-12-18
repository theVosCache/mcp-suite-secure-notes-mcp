<?php

declare(strict_types=1);

namespace App\SecureNotes\Actions\Containers;

use App\SecureNotes\Containers\ContainerPaths;
use App\SecureNotes\Containers\ContainerStore;
use App\SecureNotes\Data\ContainerConfig;
use App\SecureNotes\Data\SpaceLink;
use InvalidArgumentException;
use TheVosCache\McpSuite\Common\Support\AtomicFile;

/**
 * Deletes a project or a space from disk: its config and every vault generation. A project is first removed from
 * every space it is linked to. A space keeps its links itself, so deleting it is enough for the projects: they no
 * longer find it. Copies someone already made are not taken back. Cannot be undone.
 */
final readonly class DeleteContainer
{
    public function __construct(
        private ContainerStore $store,
        private ContainerPaths $paths,
    ) {}

    public function execute(ContainerConfig $container): void
    {
        $onDisk = $this->store->find($container->slug, $container->kind);
        if ($onDisk === null || $onDisk->id !== $container->id) {
            throw new InvalidArgumentException($container->kind->label().' not found.');
        }

        if (! $container->isSpace()) {
            foreach ($this->store->spaces() as $space) {
                if ($space->linkFor($container->id) !== null) {
                    $this->store->save($space->withLinks(array_values(array_filter(
                        $space->links,
                        fn (SpaceLink $link): bool => $link->projectId !== $container->id,
                    ))), writeLinks: true);
                }
            }
        }

        AtomicFile::deleteDirectory($this->paths->container($container->slug, $container->kind));
    }
}
