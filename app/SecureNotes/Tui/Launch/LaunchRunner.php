<?php

declare(strict_types=1);

namespace App\SecureNotes\Tui\Launch;

/**
 * Runs the commands that start a container TUI. Tests fake it, so they never open tmux windows or iTerm2 tabs.
 */
interface LaunchRunner
{
    /**
     * Run a command that returns at once (tmux, osascript).
     *
     * @param  list<string>  $command
     * @return array{exit: int, error: string}
     */
    public function run(array $command): array;

    /**
     * Run a command on the terminal itself and wait until it ends (a container TUI in this terminal).
     *
     * @param  list<string>  $command
     */
    public function runInTerminal(array $command): int;
}
