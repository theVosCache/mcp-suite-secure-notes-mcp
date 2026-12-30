<?php

declare(strict_types=1);

use Tests\Support\Processes;

it('says its name and version', function (): void {
    $process = Processes::cli($this->home, ['--version']);

    expect($process->getExitCode())->toBe(0)
        ->and($process->getOutput())->toContain('securenotes');
});

it('refuses commands until setup ran, and runs them after', function (): void {
    $before = Processes::cli($this->home, ['app:rename', '--help'], ['SECURENOTES_SETUP_EXECUTED' => 'false']);
    $after = Processes::cli($this->home, ['app:rename', '--help'], ['SECURENOTES_SETUP_EXECUTED' => 'true']);

    expect($before->getExitCode())->toBe(1)
        ->and($before->getOutput())->toBe('')
        ->and($before->getErrorOutput())->toContain('securenotes setup')
        ->and($after->getExitCode())->toBe(0);
});

it('allows setup, list, build and self-update before setup', function (): void {
    $list = Processes::cli($this->home, ['list'], ['SECURENOTES_SETUP_EXECUTED' => 'false']);

    expect($list->getExitCode())->toBe(0)
        ->and($list->getOutput())->toContain('setup')
        ->and($list->getOutput())->toContain('build')
        ->and($list->getOutput())->toContain('self-update');
});

it('stops the service before setup too, and when nothing runs', function (string $setUp): void {
    // Homebrew runs it before it removes a version: a failure would block the upgrade.
    $stop = Processes::cli($this->home, ['serve:stop'], ['SECURENOTES_SETUP_EXECUTED' => $setUp]);

    expect($stop->getExitCode())->toBe(0)
        ->and($stop->getOutput())->toContain('is not running')
        ->and($stop->getErrorOutput())->toBe('');
})->with(['true', 'false']);

it('sets up without asking when the options are given', function (): void {
    // In-process: a checkout's real binary would write the checkout's own .env.
    $this->artisan('setup', ['--timezone' => 'Europe/Amsterdam', '--no-interaction' => true])->assertExitCode(0);

    expect(true)->toBeTrue()
        ->and((string) file_get_contents($this->home.'/.env'))->toContain('SECURENOTES_TIMEZONE=Europe/Amsterdam')
        ->and((string) file_get_contents($this->home.'/.env'))->toContain('SECURENOTES_SETUP_EXECUTED=true')
        ->and(fileperms($this->home.'/.env') & 0777)->toBe(0600);
});

it('has no launchd agent: the first command or MCP call starts the service', function (): void {
    $list = Processes::cli($this->home, ['list']);

    expect($list->getOutput())->toContain('serve:start')
        ->and($list->getOutput())->toContain('serve:stop')
        ->and($list->getOutput())->not->toContain('service:install')
        ->and($list->getOutput())->not->toContain('service:uninstall');
});
