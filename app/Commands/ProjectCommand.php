<?php

declare(strict_types=1);

namespace App\Commands;

final class ProjectCommand extends ViewerCommand
{
    protected $signature = 'project {name : The project (slug or name)}';

    protected $description = 'Open a project: unlock it, its notes, linked spaces, review and project info. Quitting locks it';

    protected function kind(): string
    {
        return 'project';
    }
}
