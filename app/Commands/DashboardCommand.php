<?php

declare(strict_types=1);

namespace App\Commands;

use App\Tui\ApiBackend;
use App\Tui\Dashboard\DashboardData;
use App\Tui\Dashboard\DashboardScreen;
use App\Tui\Launch\Launcher;
use Closure;
use Illuminate\Console\Command;
use TheVosCache\McpSuite\Common\Home\HomeFolder;
use TheVosCache\McpSuite\Service\Server\ServiceDefinition;
use TheVosCache\McpSuite\Tui\TerminalRunner;
use TheVosCache\McpSuite\Tui\TimingLog;

final class DashboardCommand extends Command
{
    protected $signature = 'dashboard';

    protected $description = 'The dashboard: the keyring, projects and spaces, links and templates; opens a project or space in its own TUI';

    public function handle(ServiceDefinition $definition, HomeFolder $home): int
    {
        if (! TerminalRunner::isInteractive()) {
            $this->error('The dashboard needs an interactive terminal.');

            return self::FAILURE;
        }

        TimingLog::defaults('SECURENOTES', $home->path);
        $data = new DashboardData(new ApiBackend($definition->client(['client' => 'dashboard', 'name' => 'securenotes dashboard'])));
        $runner = new TerminalRunner;
        $suspend = fn (Closure $work, ?string $notice = null): int => (int) $runner->suspend(fn (): int => (int) $work(), $notice);
        DashboardScreen::viewer($data, Launcher::make(), $suspend, TimingLog::fromEnvironment(), (int) config('securenotes.idle_lock_seconds'))->run($runner);

        return self::SUCCESS;
    }
}
