<?php

declare(strict_types=1);

namespace App\Commands;

final class LockCommand extends ToolCommand
{
    protected $signature = 'lock {container? : project:<slug> or space:<slug>; empty locks everything}';

    protected $description = 'Lock a project or space (or everything) in the service: its key is wiped';

    public function handle(): int
    {
        $target = (string) $this->argument('container');
        $params = [];
        if ($target !== '') {
            [$kind, $slug] = array_pad(explode(':', $target, 2), 2, '');
            $params = ['kind' => $kind, 'slug' => $slug];
        }
        $result = $this->callService('lock', $params);
        if ($result === null) {
            return self::FAILURE;
        }
        $this->info($result['locked'] === [] ? 'Nothing was unlocked.' : 'Locked: '.implode(', ', $result['locked']).'.');

        return self::SUCCESS;
    }
}
