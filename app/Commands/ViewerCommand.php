<?php

declare(strict_types=1);

namespace App\Commands;

use App\SecureNotes\Tui\ApiBackend;
use App\SecureNotes\Tui\Viewer\ViewerData;
use App\SecureNotes\Tui\Viewer\ViewerScreen;
use Illuminate\Console\Command;
use RuntimeException;
use TheVosCache\McpSuite\Common\Home\HomeFolder;
use TheVosCache\McpSuite\Service\Server\ServiceDefinition;
use TheVosCache\McpSuite\Service\Server\ServiceError;
use TheVosCache\McpSuite\Tui\TerminalRunner;
use TheVosCache\McpSuite\Tui\TimingLog;

/**
 * `securenotes project <name>` and `securenotes space <name>`: the container TUI, one per container. It unlocks in
 * this process and hands the keys to the service sealed; quitting (or a closed terminal) ends its connection, and the
 * service locks the container.
 */
abstract class ViewerCommand extends Command
{
    abstract protected function kind(): string;

    public function handle(ServiceDefinition $definition, HomeFolder $home): int
    {
        if (! TerminalRunner::isInteractive()) {
            $this->error('This screen needs an interactive terminal.');

            return self::FAILURE;
        }

        TimingLog::defaults('SECURENOTES', $home->path);
        $slug = $this->slugOf((string) $this->argument('name'));
        $data = new ViewerData(new ApiBackend($definition->client(['client' => 'viewer', 'name' => "securenotes {$this->kind()} {$slug}"])), $this->kind(), $slug);
        try {
            $data->open();
        } catch (ServiceError|RuntimeException $problem) {
            $this->error($problem->getMessage());

            return self::FAILURE;
        }
        $runner = new TerminalRunner;
        ViewerScreen::viewer($data, $runner->suspend(...), TimingLog::fromEnvironment(), (int) config('securenotes.idle_lock_seconds'))->run($runner);
        $this->line("Closed {$this->kind()} {$slug}; the service locked it (a space another open TUI holds stays unlocked).");

        return self::SUCCESS;
    }

    private function slugOf(string $name): string
    {
        return strtolower(trim((string) preg_replace('/[^a-z0-9]+/i', '-', trim($name)), '-'));
    }
}
