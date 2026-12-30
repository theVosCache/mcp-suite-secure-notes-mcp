<?php

declare(strict_types=1);

use App\SecureNotes\Client\ServiceCaller;
use App\SecureNotes\Client\Unlocker;
use App\SecureNotes\Crypto\Unlock\UnlockCredentials;
use App\SecureNotes\Lifecycle\StopServiceAfterUpdate;
use Symfony\Component\Process\Process;
use Tests\Support\Processes as Tool;
use TheVosCache\McpSuite\Common\Update\AfterUpdate;
use TheVosCache\McpSuite\Service\Server\ServiceDefinition;

it('stops the running service after the swap, which wipes every key', function (): void {
    $service = Tool::serve($this->home);
    Tool::cli($this->home, ['keyring:create'], [], "keyring password\nkeyring password\n");
    Tool::cli($this->home, ['project:create', 'Acme']);
    $unlocker = new Unlocker(new ServiceCaller(Tool::client($this->home, 'viewer')));
    $unlocker->open('project', 'acme');
    $unlocker->unlock(UnlockCredentials::typed('keyring password'));
    $after = app(AfterUpdate::class);

    $after->prepare();
    $after->afterSwap();
    $service->wait();

    expect($after)->toBeInstanceOf(StopServiceAfterUpdate::class)
        ->and(file_exists(Tool::socket($this->home)))->toBeFalse()
        ->and($after->message())->toContain('Stopped the securenotes service')->toContain('locked 1 unlocked')->toContain('Access tokens ended')
        ->and((string) file_get_contents($this->home.'/log/securenotes.log'))->toContain('every key was wiped');
});

it('does nothing when no service runs', function (): void {
    $after = app(AfterUpdate::class);

    $after->prepare();
    $after->afterSwap();

    expect($after->message())->toBe('')
        ->and(file_exists(Tool::socket($this->home)))->toBeFalse();
});

it('also stops a service that started during the download, and does not say that it still runs', function (): void {
    $after = app(AfterUpdate::class);
    $after->prepare();
    $service = Tool::serve($this->home);
    $after->afterSwap();
    $service->wait();

    expect($after->message())->toContain('Stopped the securenotes service')->not->toContain('still runs')
        ->and(file_exists(Tool::socket($this->home)))->toBeFalse();
});

it('does not take a new service that started right after for the old one', function (): void {
    $old = Tool::serve($this->home);
    // Like launchd: a new service as soon as the old one is gone.
    $next = new Process(['/bin/sh', '-c', 'while kill -0 "$1" 2>/dev/null; do sleep 0.02; done; exec "$2" "$3" serve:start', 'sh', (string) $old->getPid(), PHP_BINARY, Tool::binary()], null, ['SECURENOTES_HOME' => $this->home]);
    $next->start();
    $after = app(AfterUpdate::class);
    $after->prepare();
    $after->afterSwap();

    expect($after->message())->toContain('Stopped the securenotes service')
        ->and($old->isRunning())->toBeFalse()
        ->and(Tool::waitFor(fn (): bool => file_exists(Tool::socket($this->home)), 10.0))->toBeTrue();
    Tool::client($this->home)->call('service.stop');
    $next->wait();
});

it('says so when the running service could not be stopped', function (): void {
    // Something holds the service's lock and never answers.
    $lock = $this->home.'/run/securenotes.lock';
    @mkdir(dirname($lock), 0700, true);
    $held = fopen($lock, 'c');
    flock($held, LOCK_EX);
    $definition = Mockery::mock(ServiceDefinition::class)->makePartial();
    $definition->allows(['name' => 'securenotes', 'socketPath' => Tool::socket($this->home), 'apiVersion' => 3, 'stopTimeout' => 0.3]);

    $after = new StopServiceAfterUpdate($definition);
    $after->prepare();
    $after->afterSwap();

    expect($after->message())->toContain('could not be stopped')->toContain('the old version still runs')->toContain('securenotes serve:stop');
    fclose($held);
});
