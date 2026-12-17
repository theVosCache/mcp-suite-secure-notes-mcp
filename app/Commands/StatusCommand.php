<?php

declare(strict_types=1);

namespace App\Commands;

final class StatusCommand extends ToolCommand
{
    protected $signature = 'status {--json : The status as JSON}';

    protected $description = 'Show the service: version, keyring, projects and spaces and whether they are unlocked';

    public function handle(): int
    {
        $status = $this->callService('status');
        if ($status === null) {
            return self::FAILURE;
        }
        if ($this->option('json')) {
            $this->json($status);

            return self::SUCCESS;
        }

        $this->line("securenotes {$status['version']}, service pid {$status['pid']} since {$status['started_at']}");
        $this->line("Home: {$status['home']}");
        $this->line($status['keyring'] === null ? 'No keyring yet: create one with `securenotes keyring:create`.' : "Keyring: {$status['keyring']['policy']}");
        foreach ($status['containers'] as $container) {
            $state = $container['protection'] === 'none' ? 'no password' : ($container['locked'] ? 'locked' : 'unlocked');
            $tui = $container['tui'] ? ', open in a TUI' : '';
            $this->line("  {$container['kind']} {$container['slug']}: {$state}{$tui}");
        }
        foreach ($status['codes'] ?? [] as $code) {
            $this->line("  {$code['kind']} {$code['slug']}: its viewer shows a code, used by {$code['sessions']} AI session(s)");
        }
        foreach ($status['problems'] as $problem) {
            $this->warn($problem);
        }

        return self::SUCCESS;
    }
}
