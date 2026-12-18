<?php

declare(strict_types=1);

namespace App\SecureNotes\Containers;

use App\SecureNotes\Enums\ContainerKind;
use TheVosCache\McpSuite\Common\Home\HomeFolder;

/**
 * Every path securenotes touches for the keyring, projects and spaces. Reads the home folder (the common package's
 * HomeFolder, SECURENOTES_HOME) on each call, so a test's home takes effect at once. Projects and spaces live in
 * separate folders, so a project and a space can share a name.
 */
final class ContainerPaths
{
    public function home(): string
    {
        return rtrim(resolve(HomeFolder::class)->path, DIRECTORY_SEPARATOR);
    }

    public function keyring(): string
    {
        return $this->home().DIRECTORY_SEPARATOR.'keyring.json';
    }

    public function root(ContainerKind $kind = ContainerKind::Project): string
    {
        return $this->home().DIRECTORY_SEPARATOR.$kind->folder();
    }

    public function container(string $slug, ContainerKind $kind = ContainerKind::Project): string
    {
        return $this->root($kind).DIRECTORY_SEPARATOR.$slug;
    }

    public function config(string $slug, ContainerKind $kind = ContainerKind::Project): string
    {
        return $this->container($slug, $kind).DIRECTORY_SEPARATOR.$kind->file();
    }

    public function vault(string $slug, int $generation, ContainerKind $kind = ContainerKind::Project): string
    {
        return $this->container($slug, $kind).DIRECTORY_SEPARATOR.'vault.'.$generation;
    }

    /**
     * Project templates: plain files, one per template.
     */
    public function templates(): string
    {
        return $this->home().DIRECTORY_SEPARATOR.'templates';
    }
}
