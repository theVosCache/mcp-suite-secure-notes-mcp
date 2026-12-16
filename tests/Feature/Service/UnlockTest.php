<?php

declare(strict_types=1);

use App\Client\KeyringEditor;
use App\Client\OwnRecords;
use App\Client\Unlocker;
use App\Containers\ContainerKeys;
use App\Containers\ContainerStore;
use App\Enums\ContainerKind;
use App\Exceptions\InvalidCredentials;
use App\Handover\SealedHandover;
use App\Keyring\Keyring;
use App\Service\ServiceState;
use App\Unlock\UnlockCredentials;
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
        ->and($status['keyring'])->toBe(['policy' => 'password'])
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

it('wipes every key and refuses held calls when the service stops', function (): void {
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

it('holds an AI call on a locked container while its TUI is open, and runs it on unlock', function (): void {
    $viewer = $this->svc->client('viewer');
    $unlocker = new Unlocker($viewer);
    $unlocker->open('project', 'acme');
    $mcp = $this->svc->client('mcp', 'claude-code');

    $id = $mcp->send('container.check', ['kind' => 'project', 'slug' => 'acme']);
    expect($mcp->answer($id))->toBeNull()
        ->and($viewer->events('call.held')[0]['data'])->toBe(['kind' => 'project', 'slug' => 'acme', 'client' => 'claude-code', 'method' => 'container.check']);

    $unlocker->unlock(UnlockCredentials::typed(KEYRING_PASSWORD));
    expect($mcp->answer($id))->toBe(['result' => ['unlocked' => true, 'items' => 0]]);

    $log = (string) file_get_contents($this->home.'/log.jsonl');
    expect($log)->toContain('"client":"claude-code"')->toContain('"method":"container.check"')->toContain('"target":"project:acme"')->toContain('"ok":true')
        ->and(json_decode(trim($log), true))->toHaveKeys(['time', 'client', 'method', 'target', 'ok'])->not->toHaveKey('params');
});

it('answers a held call with locked when nobody unlocks in time, and at once with no TUI open', function (): void {
    $mcp = $this->svc->client('mcp');
    expect(fn () => $mcp->call('container.check', ['kind' => 'project', 'slug' => 'acme']))->toThrow(ServiceError::class, 'is locked');

    (new Unlocker($this->svc->client('viewer')))->open('project', 'acme');
    $id = $mcp->send('container.check', ['kind' => 'project', 'slug' => 'acme']);
    $this->svc->timers->fire();

    expect($mcp->answer($id)['error']['code'])->toBe('locked');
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

it('lets go of a held call once it timed out, was answered, or its client went away', function (): void {
    $viewer = $this->svc->client('viewer');
    $unlocker = new Unlocker($viewer);
    $unlocker->open('project', 'acme');
    $mcp = $this->svc->client('mcp');

    for ($i = 0; $i < 3; $i++) {
        $mcp->send('container.check', ['kind' => 'project', 'slug' => 'acme']);
        $this->svc->timers->fire();
    }
    expect($this->svc->state()->waitingEntries())->toBe(0);

    $gone = $this->svc->client('mcp');
    $gone->send('container.check', ['kind' => 'project', 'slug' => 'acme']);
    expect($this->svc->state()->waitingEntries())->toBe(1);
    $gone->client->disconnect();
    expect($this->svc->state()->waitingEntries())->toBe(0);

    $id = $mcp->send('container.check', ['kind' => 'project', 'slug' => 'acme']);
    $unlocker->unlock(UnlockCredentials::typed(KEYRING_PASSWORD));
    expect($mcp->answer($id)['result']['unlocked'])->toBeTrue()
        ->and($this->svc->state()->waitingEntries())->toBe(0);
});
