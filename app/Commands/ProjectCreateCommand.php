<?php

declare(strict_types=1);

namespace App\Commands;

final class ProjectCreateCommand extends ContainerCreateCommand
{
    protected $signature = 'project:create {name} {--protection=keyring : keyring, own (its own password) or none}';

    protected $description = 'Create a project';

    protected function kind(): string
    {
        return 'project';
    }
}
