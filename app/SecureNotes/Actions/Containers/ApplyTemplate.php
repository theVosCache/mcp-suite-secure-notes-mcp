<?php

declare(strict_types=1);

namespace App\SecureNotes\Actions\Containers;

use App\SecureNotes\Actions\Spaces\LinkSpace;
use App\SecureNotes\Containers\ContainerStore;
use App\SecureNotes\Data\ContainerConfig;
use App\SecureNotes\Data\ProjectTemplate;
use App\SecureNotes\Enums\ContainerKind;
use App\SecureNotes\Enums\LinkMode;
use InvalidArgumentException;

/**
 * Gives a new project its type: records the template it was made with and links the template's spaces (read). A
 * space the template names that no longer exists is skipped and reported.
 */
final readonly class ApplyTemplate
{
    public function __construct(
        private ContainerStore $store,
        private LinkSpace $link,
    ) {}

    /**
     * @return array{config: ContainerConfig, linked: list<string>, missing: list<string>} the project, the names of
     *                                                                                     the spaces linked and the slugs that were not found
     */
    public function execute(ContainerConfig $project, ProjectTemplate $template): array
    {
        throw_if($project->isSpace(), InvalidArgumentException::class, 'Only a project has a template.');

        $config = $project->withTemplate($template->slug);
        $this->store->save($config);

        $linked = [];
        $missing = [];
        foreach ($template->links as $slug) {
            $space = $this->store->find($slug, ContainerKind::Space);
            if ($space === null) {
                $missing[] = $slug;

                continue;
            }

            // Linked already when a create is sent again.
            if ($space->linkFor($config->id) === null) {
                $this->link->execute($config, $space, LinkMode::Read);
            }
            $linked[] = $space->name;
        }

        return ['config' => $config, 'linked' => $linked, 'missing' => $missing];
    }
}
