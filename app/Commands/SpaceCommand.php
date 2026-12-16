<?php

declare(strict_types=1);

namespace App\Commands;

final class SpaceCommand extends ViewerCommand
{
    protected $signature = 'space {name : The space (slug or name)}';

    protected $description = 'Open a space: unlock it and its notes. Quitting locks it, unless an open project TUI also holds it';

    protected function kind(): string
    {
        return 'space';
    }
}
