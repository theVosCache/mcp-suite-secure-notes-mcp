<?php

declare(strict_types=1);

namespace App\SecureNotes\Tui\Launch;

use Symfony\Component\Process\Process;

final class ProcessLaunchRunner implements LaunchRunner
{
    public function run(array $command): array
    {
        $process = new Process($command);
        $process->setTimeout(15);
        $process->run();

        return ['exit' => (int) $process->getExitCode(), 'error' => trim($process->getErrorOutput())];
    }

    public function runInTerminal(array $command): int
    {
        $process = new Process($command);
        $process->setTimeout(null);
        $process->setTty(true);

        return (int) $process->run();
    }
}
