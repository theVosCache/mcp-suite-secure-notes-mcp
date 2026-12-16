<?php

declare(strict_types=1);

namespace App\Commands;

final class LinkCommand extends ToolCommand
{
    protected $signature = 'link {project} {space} {--write : The project may write in the space (default: read only)} {--remove : Remove the link}';

    protected $description = 'Link a space to a project, change the link, or remove it';

    public function handle(): int
    {
        $params = ['project' => (string) $this->argument('project'), 'space' => (string) $this->argument('space')];
        if ($this->option('remove')) {
            $result = $this->callService('container.unlink', $params);
            $done = "Unlinked {$params['space']} from {$params['project']}.";
        } else {
            $mode = $this->option('write') ? 'write' : 'read';
            $list = $this->callService('container.list') ?? ['containers' => []];
            $already = false;
            foreach ($list['containers'] as $container) {
                if ($container['kind'] === 'space' && $container['slug'] === $params['space']) {
                    foreach ($container['links'] as $link) {
                        $already = $already || $link['project'] === $params['project'];
                    }
                }
            }
            $result = $this->callService($already ? 'container.link.mode' : 'container.link', [...$params, 'mode' => $mode]);
            $done = "Linked {$params['space']} to {$params['project']} ({$mode}).";
        }
        if ($result === null) {
            return self::FAILURE;
        }
        $this->info($done);

        return self::SUCCESS;
    }
}
