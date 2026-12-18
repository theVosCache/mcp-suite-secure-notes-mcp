<?php

declare(strict_types=1);

use App\SecureNotes\Client\KeyringEditor;
use App\SecureNotes\Client\OwnRecords;
use App\SecureNotes\Client\Unlocker;
use App\SecureNotes\Containers\ContainerKeys;
use App\SecureNotes\Containers\ContainerStore;
use App\SecureNotes\Crypto\CryptoService;
use App\SecureNotes\Crypto\Handover\SealedHandover;
use App\SecureNotes\Crypto\Unlock\Credentials;
use App\SecureNotes\Crypto\Unlock\UnlockCredentials;
use App\SecureNotes\Crypto\Vault\ItemId;
use App\SecureNotes\Enums\ContainerKind;
use App\SecureNotes\Exceptions\InvalidCredentials;
use App\SecureNotes\Server\Methods\ContainerMethods;
use Tests\Support\InProcess;
use TheVosCache\McpSuite\Service\Server\ServiceError;

beforeEach(function (): void {
    $this->svc = new InProcess;
    $this->cli = $this->svc->client('cli');
    (new KeyringEditor($this->cli))->create('keyring password');
    foreach (['Alpha', 'Beta'] as $name) {
        $this->cli->call('container.create', ['name' => $name, 'kind' => 'project', 'protection' => 'keyring']);
    }
    $this->cli->call('container.create', ['name' => 'Team', 'kind' => 'space', 'protection' => 'keyring']);
    $this->cli->call('container.link', ['project' => 'alpha', 'space' => 'team', 'mode' => 'write']);
    $this->cli->call('container.link', ['project' => 'beta', 'space' => 'team']);
});

function containerState(InProcess $svc, string $kind, string $slug): array
{
    foreach ($svc->client('cli')->call('container.list')['containers'] as $container) {
        if ($container['kind'] === $kind && $container['slug'] === $slug) {
            return $container;
        }
    }

    throw new RuntimeException("no {$kind} {$slug}");
}

function openTui(InProcess $svc, string $kind, string $slug, ?string $password = 'keyring password'): array
{
    $viewer = $svc->client('viewer');
    $unlocker = new Unlocker($viewer);
    $unlocker->open($kind, $slug);
    if ($password !== null) {
        $unlocker->unlock(UnlockCredentials::typed($password));
    }

    return [$viewer, $unlocker];
}

it('lists links on both sides with their mode', function (): void {
    expect(containerState($this->svc, 'space', 'team')['links'])->toBe([['project' => 'alpha', 'mode' => 'write'], ['project' => 'beta', 'mode' => 'read']])
        ->and(containerState($this->svc, 'project', 'alpha')['linked'])->toBe([['space' => 'team', 'mode' => 'write']]);

    $this->cli->call('container.link.mode', ['project' => 'beta', 'space' => 'team', 'mode' => 'write']);
    $this->cli->call('container.unlink', ['project' => 'alpha', 'space' => 'team']);

    expect(containerState($this->svc, 'space', 'team')['links'])->toBe([['project' => 'beta', 'mode' => 'write']]);
});

it('refuses to link a space to a space, and keeps no key in a link', function (): void {
    $this->cli->call('container.create', ['name' => 'Other', 'kind' => 'space', 'protection' => 'none']);

    expect(fn () => $this->cli->call('container.link', ['project' => 'team', 'space' => 'other']))->toThrow(ServiceError::class, "no project 'team'")
        ->and(json_encode(app(ContainerStore::class)->find('team', ContainerKind::Space)->links))->not->toContain('key');
});

it('opens a shared space in two project TUIs at once; it locks only when the last one closes', function (): void {
    [$alpha] = openTui($this->svc, 'project', 'alpha');
    expect(containerState($this->svc, 'space', 'team')['locked'])->toBeFalse();

    [$beta] = openTui($this->svc, 'project', 'beta');
    $alpha->client->disconnect();
    expect(containerState($this->svc, 'project', 'alpha')['locked'])->toBeTrue()
        ->and(containerState($this->svc, 'space', 'team')['locked'])->toBeFalse();

    $beta->client->disconnect();
    expect(containerState($this->svc, 'space', 'team')['locked'])->toBeTrue();
});

it('opens the space\'s own TUI beside the project TUIs that hold it', function (): void {
    [$alpha] = openTui($this->svc, 'project', 'alpha');
    [$team] = openTui($this->svc, 'space', 'team', null);

    expect(containerState($this->svc, 'space', 'team'))->toMatchArray(['locked' => false, 'tui' => true]);

    $alpha->client->disconnect();
    expect(containerState($this->svc, 'space', 'team')['locked'])->toBeFalse();
    $team->client->disconnect();
    expect(containerState($this->svc, 'space', 'team')['locked'])->toBeTrue();
});

it('reuses an unlocked space with its own password in a second project, without the password (decision 16)', function (): void {
    $records = OwnRecords::make('space password');
    $this->cli->call('container.create', ['name' => 'Vault', 'kind' => 'space', 'protection' => 'own', 'encryption' => $records['encryption'], 'keypair' => $records['keypair']]);
    $this->cli->call('container.link', ['project' => 'alpha', 'space' => 'vault']);
    $this->cli->call('container.link', ['project' => 'beta', 'space' => 'vault']);

    [$alpha, $alphaUnlocker] = openTui($this->svc, 'project', 'alpha');
    expect(containerState($this->svc, 'space', 'vault')['locked'])->toBeTrue();
    $alphaUnlocker->unlockSpace('vault', UnlockCredentials::typed('space password'));

    [$beta] = openTui($this->svc, 'project', 'beta');
    $alpha->client->disconnect();

    expect(containerState($this->svc, 'space', 'vault')['locked'])->toBeFalse()
        ->and($beta->transcript())->not->toContain('space password');
    $beta->client->disconnect();
    expect(containerState($this->svc, 'space', 'vault')['locked'])->toBeTrue();
});

it('changes an own container\'s password from records made in the client', function (): void {
    $records = OwnRecords::make('old password');
    $this->cli->call('container.create', ['name' => 'Private', 'kind' => 'project', 'protection' => 'own', 'encryption' => $records['encryption'], 'keypair' => $records['keypair']]);
    $config = app(ContainerStore::class)->find('private');
    $masterKey = (string) app(ContainerKeys::class)->masterKey($config, null, UnlockCredentials::typed('old password'));
    $new = app(Credentials::class)->changePassword($config->ownEncryption(), $masterKey, 'new password');

    $this->cli->call('container.records.replace', ['kind' => 'project', 'slug' => 'private', 'encryption' => $new->toArray(), 'hash' => ContainerMethods::recordsHash($config)]);

    $unlocker = new Unlocker($this->svc->client('viewer'));
    $unlocker->open('project', 'private');
    expect(fn () => $unlocker->unlock(UnlockCredentials::typed('old password')))->toThrow(InvalidCredentials::class)
        ->and($unlocker->unlock(UnlockCredentials::typed('new password')))->toBe(['private'])
        ->and(fn () => $this->cli->call('container.records.replace', ['kind' => 'project', 'slug' => 'private', 'encryption' => $new->toArray(), 'hash' => 'stale']))
        ->toThrow(ServiceError::class, 'changed since');
});

it('changes protection through the service and keeps every note readable', function (): void {
    [$viewer] = openTui($this->svc, 'project', 'alpha');
    $session = $this->svc->state()->allHeld()['project:alpha']->session;
    $id = ItemId::generate();
    $session->vault()->write($id, 'a note');

    $viewer->call('container.protection', ['kind' => 'project', 'slug' => 'alpha', 'protection' => 'none']);
    expect(app(ContainerStore::class)->find('alpha')->protection->value)->toBe('none')
        ->and((string) file_get_contents("{$this->home}/projects/alpha/vault.2/{$id}"))->toBe('a note');

    $viewer->call('container.protection', ['kind' => 'project', 'slug' => 'alpha', 'protection' => 'keyring']);
    $config = app(ContainerStore::class)->find('alpha');
    expect($config->protection->value)->toBe('keyring')
        ->and((string) file_get_contents("{$this->home}/projects/alpha/vault.3/{$id}"))->toStartWith('SNV1')->not->toContain('a note');
});

it('moves to its own password with a new key the client made and sealed', function (): void {
    [$viewer, $unlocker] = openTui($this->svc, 'project', 'alpha');
    $session = $this->svc->state()->allHeld()['project:alpha']->session;
    $id = ItemId::generate();
    $session->vault()->write($id, 'a note');
    $config = app(ContainerStore::class)->find('alpha');
    $run = $this->svc->state()->runKey()->publicKey();

    $enrolled = app(Credentials::class)->enroll('own password');
    $sealed = app(SealedHandover::class)->seal($enrolled['master_key'], $config, $run);
    app(CryptoService::class)->wipe($enrolled['master_key']);
    $viewer->call('container.protection', ['kind' => 'project', 'slug' => 'alpha', 'protection' => 'own', 'encryption' => $enrolled['encryption']->toArray(), 'sealed_key' => $sealed]);
    $viewer->client->disconnect();

    [, $again] = openTui($this->svc, 'project', 'alpha', null);
    $again->unlock(UnlockCredentials::typed('own password'));
    expect($this->svc->state()->allHeld()['project:alpha']->session->vault()->read($id))->toBe('a note');
});

it('deletes a project, its links from every space, and refuses while a TUI has it', function (): void {
    [$alpha] = openTui($this->svc, 'project', 'alpha', null);
    expect(fn () => $this->cli->call('container.delete', ['kind' => 'project', 'slug' => 'alpha', 'confirm' => 'Alpha']))->toThrow(ServiceError::class, 'open in a TUI');
    $alpha->client->disconnect();

    expect(fn () => $this->cli->call('container.delete', ['kind' => 'project', 'slug' => 'alpha', 'confirm' => 'nope']))->toThrow(ServiceError::class, 'send its name');
    $this->cli->call('container.delete', ['kind' => 'project', 'slug' => 'alpha', 'confirm' => 'Alpha']);

    expect(is_dir("{$this->home}/projects/alpha"))->toBeFalse()
        ->and(containerState($this->svc, 'space', 'team')['links'])->toBe([['project' => 'beta', 'mode' => 'read']]);
});

it('keeps a space held by every open project TUI, whatever order they were opened and unlocked in', function (): void {
    $records = OwnRecords::make('space password');
    $this->cli->call('container.create', ['name' => 'Vault', 'kind' => 'space', 'protection' => 'own', 'encryption' => $records['encryption'], 'keypair' => $records['keypair']]);
    $this->cli->call('container.link', ['project' => 'alpha', 'space' => 'vault']);
    $this->cli->call('container.link', ['project' => 'beta', 'space' => 'vault']);

    [$alpha, $alphaUnlocker] = openTui($this->svc, 'project', 'alpha');
    [$beta] = openTui($this->svc, 'project', 'beta');
    [$own] = openTui($this->svc, 'space', 'vault', null);
    expect(containerState($this->svc, 'space', 'vault')['locked'])->toBeTrue();

    $alphaUnlocker->unlockSpace('vault', UnlockCredentials::typed('space password'));
    $alpha->client->disconnect();
    expect(containerState($this->svc, 'space', 'vault')['locked'])->toBeFalse();

    $beta->client->disconnect();
    expect(containerState($this->svc, 'space', 'vault')['locked'])->toBeFalse();

    $own->client->disconnect();
    expect(containerState($this->svc, 'space', 'vault')['locked'])->toBeTrue();
});
