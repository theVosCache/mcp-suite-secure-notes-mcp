<?php

declare(strict_types=1);

use App\SecureNotes\Client\KeyringEditor;
use App\SecureNotes\Client\OwnRecords;
use App\SecureNotes\Client\Unlocker;
use App\SecureNotes\Containers\ContainerKeys;
use App\SecureNotes\Containers\ContainerStore;
use App\SecureNotes\Crypto\Handover\SealedHandover;
use App\SecureNotes\Crypto\Keyring\Keyring;
use App\SecureNotes\Crypto\Unlock\UnlockCredentials;
use App\SecureNotes\Enums\ContainerKind;
use App\SecureNotes\Exceptions\InvalidCredentials;
use App\SecureNotes\Server\ServiceState;
use Tests\Support\InProcess;
use TheVosCache\McpSuite\Service\Server\ServiceDefinition;
use TheVosCache\McpSuite\Service\Server\ServiceError;

const KEYRING_PASSWORD = 'keyring password';

beforeEach(function (): void {
    $this->svc = new InProcess;
    $this->cli = $this->svc->client('cli');
    $this->recovery = (new KeyringEditor($this->cli))->create(KEYRING_PASSWORD);
    $this->cli->call('container.create', ['name' => 'Acme', 'kind' => 'project', 'protection' => 'keyring']);
});

function keyOf(string $slug, ContainerKind $kind = ContainerKind::Project): string
{
    $config = app(ContainerStore::class)->find($slug, $kind);
    $keyring = app(Keyring::class)->unlock(UnlockCredentials::typed(KEYRING_PASSWORD));
    try {
        return (string) app(ContainerKeys::class)->masterKey($config, $keyring);
    } finally {
        $keyring->wipe();
    }
}

function lockedOf(InProcess $svc, string $slug, string $kind = 'project'): bool
{
    foreach ($svc->client('cli')->call('container.list')['containers'] as $container) {
        if ($container['slug'] === $slug && $container['kind'] === $kind) {
            return $container['locked'];
        }
    }

    throw new RuntimeException("no {$kind} {$slug}");
}

it('starts locked: every encrypted container is locked and the status says so', function (): void {
    $status = $this->cli->call('status');

    expect(lockedOf($this->svc, 'acme'))->toBeTrue()
        ->and($status['keyring'])->toBe(['policy' => 'password', 'checked' => true])
        ->and($status['containers'][0])->toMatchArray(['slug' => 'acme', 'protection' => 'keyring', 'locked' => true]);
});

it('unlocks through the sealed handover; the client keeps nothing and no secret crosses the socket', function (): void {
    $viewer = $this->svc->client('viewer');
    $unlocker = new Unlocker($viewer);
    $unlocker->open('project', 'acme');

    expect($unlocker->unlock(UnlockCredentials::typed(KEYRING_PASSWORD)))->toBe(['acme'])
        ->and(lockedOf($this->svc, 'acme'))->toBeFalse();

    $key = keyOf('acme');
    $lines = $viewer->transcript()."\n".$this->cli->transcript();
    expect($lines)->not->toContain(KEYRING_PASSWORD)
        ->and($lines)->not->toContain($this->recovery)
        ->and($lines)->not->toContain(base64_encode($key))
        ->and($lines)->not->toContain(bin2hex($key))
        ->and(array_keys(get_object_vars($unlocker)))->not->toContain('masterKey');
});

it('keeps passwords out of the socket for keyring creation and a password change too', function (): void {
    (new KeyringEditor($this->cli))->changePassword(UnlockCredentials::typed(KEYRING_PASSWORD), 'a new password');

    $viewer = $this->svc->client('viewer');
    $unlocker = new Unlocker($viewer);
    $unlocker->open('project', 'acme');

    expect($this->cli->transcript())->not->toContain(KEYRING_PASSWORD)->not->toContain('a new password')->not->toContain($this->recovery)
        ->and(fn () => $unlocker->unlock(UnlockCredentials::typed(KEYRING_PASSWORD)))->toThrow(InvalidCredentials::class)
        ->and($unlocker->unlock(UnlockCredentials::typed('a new password')))->toBe(['acme']);
});

it('refuses a keyring change based on an older keyring, and a keyring swapped for another', function (): void {
    $old = $this->cli->call('keyring.get');
    (new KeyringEditor($this->cli))->changePassword(UnlockCredentials::typed(KEYRING_PASSWORD), 'a new password');

    expect(fn () => $this->cli->call('keyring.replace', ['keyring' => $old['keyring'], 'hash' => $old['hash']]))
        ->toThrow(ServiceError::class, 'changed since it was read');

    $current = $this->cli->call('keyring.get');
    $other = [...$current['keyring'], 'id' => '00000000-0000-4000-8000-000000000000'];
    expect(fn () => $this->cli->call('keyring.replace', ['keyring' => $other, 'hash' => $current['hash']]))
        ->toThrow(ServiceError::class, 'cannot be swapped');
});

it('allows one TUI per container', function (): void {
    (new Unlocker($this->svc->client('viewer')))->open('project', 'acme');

    expect(fn () => (new Unlocker($this->svc->client('viewer')))->open('project', 'acme'))
        ->toThrow(ServiceError::class, 'already open in another TUI');
});

it('locks when its TUI goes away, locks, idles out, or the CLI locks it', function (): void {
    $open = function (): array {
        $viewer = $this->svc->client('viewer');
        $unlocker = new Unlocker($viewer);
        $unlocker->open('project', 'acme');
        $unlocker->unlock(UnlockCredentials::typed(KEYRING_PASSWORD));

        return [$viewer, $unlocker];
    };

    [$viewer] = $open();
    $viewer->client->disconnect();
    expect(lockedOf($this->svc, 'acme'))->toBeTrue();

    [$viewer, $unlocker] = $open();
    expect($unlocker->lock())->toBe(['project:acme'])
        ->and(lockedOf($this->svc, 'acme'))->toBeTrue();
    $viewer->client->disconnect();

    [$viewer] = $open();
    $this->svc->now += 1799;
    $this->svc->timers->tick();
    expect(lockedOf($this->svc, 'acme'))->toBeFalse();
    $viewer->call('tui.activity');
    $this->svc->now += 1799;
    $this->svc->timers->tick();
    expect(lockedOf($this->svc, 'acme'))->toBeFalse();
    $this->svc->now += 1;
    $this->svc->timers->tick();
    $events = $this->cli->events('lock.changed');
    expect(lockedOf($this->svc, 'acme'))->toBeTrue()
        ->and($events[array_key_last($events)]['data'])->toMatchArray(['slug' => 'acme', 'locked' => true, 'why' => 'idle']);
    $viewer->client->disconnect();

    $open();
    expect($this->cli->call('lock', ['kind' => 'project', 'slug' => 'acme'])['locked'])->toBe(['project:acme'])
        ->and(lockedOf($this->svc, 'acme'))->toBeTrue();
});

it('wipes every key and every code when the service stops', function (): void {
    $viewer = $this->svc->client('viewer');
    $unlocker = new Unlocker($viewer);
    $unlocker->open('project', 'acme');
    $unlocker->unlock(UnlockCredentials::typed(KEYRING_PASSWORD));
    $session = $this->svc->state()->allHeld()['project:acme']->session;

    $this->svc->stop();

    expect($session->masterKey())->toBeNull()
        ->and($session->isLocked())->toBeTrue()
        ->and($this->svc->state()->allHeld())->toBe([])
        ->and($this->svc->state()->runKey()->isWiped())->toBeTrue();
});

it('answers an AI call on a locked container at once, and runs it through the viewer\'s code once unlocked', function (): void {
    $viewer = $this->svc->client('viewer');
    $unlocker = new Unlocker($viewer);
    $opened = $unlocker->open('project', 'acme');
    $mcp = $this->svc->client('mcp', 'claude-code');

    // Locked: no code yet, and nothing waits.
    expect($opened)->not->toHaveKey('code')
        ->and($mcp->client->error('container.check', ['kind' => 'project', 'slug' => 'acme'])['code'])->toBe('refused')
        ->and($mcp->client->error('session.use', ['kind' => 'project', 'slug' => 'acme'])['code'])->toBe('code_needed');

    $unlocker->unlock(UnlockCredentials::typed(KEYRING_PASSWORD));
    $mcp->call('session.use', ['code' => $unlocker->code]);
    expect($mcp->call('container.check', ['kind' => 'project', 'slug' => 'acme']))->toBe(['unlocked' => true, 'items' => 0])
        ->and($viewer->events('call.held'))->toBe([]);

    $log = (string) file_get_contents($this->home.'/log.jsonl');
    $last = json_decode(collect(explode("\n", trim($log)))->last(), true);
    expect($last)->toMatchArray(['client' => 'claude-code', 'method' => 'container.check', 'target' => 'project:acme', 'ok' => true])
        ->and($last['access'])->toStartWith('ai-')
        ->and($log)->not->toContain($unlocker->code)->not->toContain(str_replace('-', '', $unlocker->code))
        ->and($last)->not->toHaveKey('params');
});

it('refuses an AI the keyring, container changes, unlocking and locking', function (string $method): void {
    $mcp = $this->svc->client('mcp');

    expect(fn () => $mcp->call($method, ['kind' => 'project', 'slug' => 'acme']))->toThrow(ServiceError::class);
    expect($mcp->client->error($method, ['kind' => 'project', 'slug' => 'acme'])['code'])->toBe('refused');
})->with(['keyring.get', 'keyring.replace', 'container.create', 'container.delete', 'container.protection', 'tui.open', 'unlock', 'lock', 'service.stop']);

it('refuses tui.open and unlock to the CLI', function (string $method): void {
    expect($this->cli->client->error($method, ['kind' => 'project', 'slug' => 'acme'])['code'])->toBe('refused');
})->with(['tui.open', 'unlock', 'tui.activity']);

it('refuses a seal from an earlier service run', function (): void {
    $old = new InProcess;
    $oldViewer = $old->client('viewer');
    $oldRun = base64_decode($oldViewer->call('tui.open', ['kind' => 'project', 'slug' => 'acme'])['run_key']);
    $config = app(ContainerStore::class)->find('acme');
    $seal = app(SealedHandover::class)->seal(keyOf('acme'), $config, $oldRun);
    $old->stop();
    app()->forgetInstance(ServiceState::class);
    app()->forgetInstance(ServiceDefinition::class);

    $new = new InProcess;
    $viewer = $new->client('viewer');
    $viewer->call('tui.open', ['kind' => 'project', 'slug' => 'acme']);

    expect(fn () => $viewer->call('unlock', ['seals' => [$config->id => $seal]]))->toThrow(ServiceError::class, 'does not open');
});

it('refuses a seal for a container the TUI did not open', function (): void {
    $this->cli->call('container.create', ['name' => 'Other', 'kind' => 'project', 'protection' => 'keyring']);
    $viewer = $this->svc->client('viewer');
    $run = base64_decode($viewer->call('tui.open', ['kind' => 'project', 'slug' => 'acme'])['run_key']);
    $other = app(ContainerStore::class)->find('other');
    $seal = app(SealedHandover::class)->seal(keyOf('other'), $other, $run);

    expect(fn () => $viewer->call('unlock', ['seals' => [$other->id => $seal]]))->toThrow(ServiceError::class, 'did not open');
});

it('makes a container with its own password from records made in the client', function (): void {
    $records = OwnRecords::make('own password');
    $this->cli->call('container.create', ['name' => 'Private', 'kind' => 'project', 'protection' => 'own', 'encryption' => $records['encryption'], 'keypair' => $records['keypair']]);
    $viewer = $this->svc->client('viewer');
    $unlocker = new Unlocker($viewer);
    $unlocker->open('project', 'private');

    expect($unlocker->unlock(UnlockCredentials::typed('own password')))->toBe(['private'])
        ->and($this->cli->transcript())->not->toContain('own password')->not->toContain($records['recovery_key']);
});
