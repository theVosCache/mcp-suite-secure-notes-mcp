<?php

declare(strict_types=1);

namespace App\SecureNotes\Actions\Containers;

use App\SecureNotes\Containers\ContainerStore;
use App\SecureNotes\Data\ContainerConfig;
use InvalidArgumentException;

final readonly class RenameContainer
{
    public function __construct(private ContainerStore $store) {}

    /**
     * Change the name that is shown. The slug, and so the folder, stays the same: links, viewer records and the
     * commands that take a slug keep working.
     *
     * @throws InvalidArgumentException
     */
    public function execute(ContainerConfig $config, string $name): ContainerConfig
    {
        $onDisk = $this->store->find($config->slug, $config->kind) ?? throw new InvalidArgumentException($config->kind->label().' not found.');
        $updated = $onDisk->withName($this->store->validName($name, $config->kind, $config->id));
        $this->store->save($updated);

        return $updated;
    }
}
