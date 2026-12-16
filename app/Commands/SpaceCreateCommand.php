<?php

declare(strict_types=1);

namespace App\Commands;

final class SpaceCreateCommand extends ContainerCreateCommand
{
    protected $signature = 'space:create {name} {--protection=keyring : keyring, own (its own password) or none}';

    protected $description = 'Create a space: shared notes that projects link to';

    protected function kind(): string
    {
        return 'space';
    }
}
