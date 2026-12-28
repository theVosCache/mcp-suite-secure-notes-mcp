<?php

declare(strict_types=1);

use App\SecureNotes\Client\ServiceCaller;
use App\SecureNotes\Client\Unlocker;
use App\SecureNotes\Crypto\Unlock\UnlockCredentials;
use App\SecureNotes\Lifecycle\StopServiceAfterUpdate;
use Tests\Support\Processes as Tool;
use TheVosCache\McpSuite\Common\Update\AfterUpdate;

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

it('says that the old version still runs when a service started during the download', function (): void {
    $after = app(AfterUpdate::class);
    $after->prepare();
    $service = Tool::serve($this->home);
    $after->afterSwap();

    expect($after->message())->toContain('the old version still runs')->toContain('securenotes serve:stop');
    $service->stop();
});

it('says so when the running service could not be stopped', function (): void {
    $service = Tool::serve($this->home);
    $after = app(AfterUpdate::class);
    $after->prepare();
    // The connection it made goes away before the stop: the stop cannot be sent, and the socket stays.
    (fn () => $this->client = null)->call($after);
    $after->afterSwap();

    expect($after->message())->toContain('could not be stopped')->toContain('securenotes serve:stop')
        ->and(file_exists(Tool::socket($this->home)))->toBeTrue();
    $service->stop();
});
