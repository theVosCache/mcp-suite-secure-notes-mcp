<?php

declare(strict_types=1);

use App\SecureNotes\Client\ServiceCaller;
use App\SecureNotes\Client\Unlocker;
use App\SecureNotes\Containers\ContainerKeys;
use App\SecureNotes\Containers\ContainerStore;
use App\SecureNotes\Crypto\Handover\SealedHandover;
use App\SecureNotes\Crypto\Keyring\Keyring;
use App\SecureNotes\Crypto\Unlock\UnlockCredentials;
use Tests\Support\Processes as Tool;
use TheVosCache\McpSuite\Service\Server\ServiceError;

beforeEach(function (): void {
    $this->service = Tool::serve($this->home);
    $made = Tool::cli($this->home, ['keyring:create'], [], "keyring password\nkeyring password\n");
    expect($made->getExitCode())->toBe(0);
    $this->recoveryLine = trim((string) preg_replace('/.*\n\s+([0-9A-F-]{71})\s*$/s', '$1', $made->getOutput()));
    expect(Tool::cli($this->home, ['project:create', 'Acme'])->getExitCode())->toBe(0);
});

function locked(string $home, string $slug): bool
{
    foreach (Tool::client($home)->call('container.list')['containers'] as $container) {
        if ($container['slug'] === $slug) {
            return $container['locked'];
        }
    }

    throw new RuntimeException("no {$slug}");
}

it('unlocks from a TUI client process through the real socket, and locks again when that client goes away', function (): void {
    $client = Tool::client($this->home, 'viewer');
    $unlocker = new Unlocker(new ServiceCaller($client));
    $unlocker->open('project', 'acme');

    expect($unlocker->unlock(UnlockCredentials::typed('keyring password')))->toBe(['acme'])
        ->and(locked($this->home, 'acme'))->toBeFalse();

    $client->close();
    Tool::waitFor(fn (): bool => locked($this->home, 'acme'), 5.0);
    expect(locked($this->home, 'acme'))->toBeTrue();
});

it('wipes the keys on SIGTERM; the next service starts locked and refuses the old seals', function (): void {
    $unlocker = new Unlocker(new ServiceCaller(Tool::client($this->home, 'viewer')));
    $opened = $unlocker->open('project', 'acme');
    $unlocker->unlock(UnlockCredentials::typed('keyring password'));
    $config = app(ContainerStore::class)->find('acme');
    $keyring = app(Keyring::class)->unlock(UnlockCredentials::typed('keyring password'));
    $seal = app(SealedHandover::class)->seal((string) app(ContainerKeys::class)->masterKey($config, $keyring), $config, (string) base64_decode($opened['run_key']));
    $keyring->wipe();

    $this->service->signal(SIGTERM);
    $this->service->wait();
    expect($this->service->getExitCode())->toBe(0)
        ->and((string) file_get_contents($this->home.'/log/securenotes.log'))->toContain('every key was wiped');

    Tool::serve($this->home);
    expect(locked($this->home, 'acme'))->toBeTrue();
    $viewer = Tool::client($this->home, 'viewer');
    $viewer->call('tui.open', ['kind' => 'project', 'slug' => 'acme']);
    expect(fn () => $viewer->call('unlock', ['seals' => [$config->id => $seal]]))->toThrow(ServiceError::class, 'does not open');
});

it('stops on service.stop from the CLI, after wiping every key', function (): void {
    $unlocker = new Unlocker(new ServiceCaller(Tool::client($this->home, 'viewer')));
    $unlocker->open('project', 'acme');
    $unlocker->unlock(UnlockCredentials::typed('keyring password'));

    expect(Tool::cli($this->home, ['serve:stop'])->getExitCode())->toBe(0);
    $this->service->wait();

    expect((string) file_get_contents($this->home.'/log/securenotes.log'))->toContain('locked project:acme (stopping)')->toContain('every key was wiped');
});

it('keeps passwords and recovery keys out of the logs', function (): void {
    $unlocker = new Unlocker(new ServiceCaller(Tool::client($this->home, 'viewer')));
    $unlocker->open('project', 'acme');
    $unlocker->unlock(UnlockCredentials::typed('keyring password'));

    $logs = (string) file_get_contents($this->home.'/log/securenotes.log');
    expect($logs)->not->toContain('keyring password')
        ->and($this->recoveryLine)->toMatch('/^[0-9A-F]{8}(-[0-9A-F]{8}){7}$/')
        ->and($logs)->not->toContain($this->recoveryLine);
});
