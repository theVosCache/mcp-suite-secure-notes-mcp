<?php

declare(strict_types=1);

use App\SecureNotes\Containers\ContainerPaths;
use App\SecureNotes\Containers\ContainerStore;
use App\SecureNotes\Data\ContainerConfig;
use App\SecureNotes\Data\SpaceLink;
use App\SecureNotes\Enums\ContainerKind;
use App\SecureNotes\Enums\LinkMode;
use App\SecureNotes\Enums\ModuleId;
use App\SecureNotes\Enums\Protection;

beforeEach(function () {
    $this->home = useTemporaryHome();
    $this->store = app(ContainerStore::class);
});

it('creates a plain project with an empty vault and a version 2 config', function () {
    $config = $this->store->prepare('Acme Corp');
    $this->store->create($config);

    $data = json_decode(file_get_contents("{$this->home}/projects/acme-corp/project.json"), true);

    expect(is_dir("{$this->home}/projects/acme-corp/vault.1"))->toBeTrue()
        ->and($data)->toMatchArray(['version' => 2, 'kind' => 'project', 'name' => 'Acme Corp', 'slug' => 'acme-corp', 'protection' => 'none', 'keyring' => null, 'encryption' => null, 'keypair' => null, 'vault_generation' => 1])
        ->and($data)->not->toHaveKey('links')
        ->and($this->store->find('acme-corp')->id)->toBe($config->id);
});

it('keeps projects and spaces apart, so they can share a name', function () {
    $this->store->create($this->store->prepare('Shared'));
    $this->store->create($this->store->prepare('Shared', ContainerKind::Space));

    expect($this->store->find('shared')->isSpace())->toBeFalse()
        ->and($this->store->find('shared', ContainerKind::Space)->isSpace())->toBeTrue()
        ->and(json_decode(file_get_contents("{$this->home}/spaces/shared/space.json"), true)['links'])->toBe([]);
});

it('refuses empty, too long, unnamed and duplicate names', function (string $name, string $message) {
    $this->store->create($this->store->prepare('Taken'));

    expect(fn () => $this->store->prepare($name))->toThrow(InvalidArgumentException::class, $message);
})->with([
    'empty' => ['  ', 'name is required'],
    'too long' => [str_repeat('a', 121), 'must not exceed 120'],
    'no letters' => ['!!!', 'must contain letters or numbers'],
    'duplicate' => ['taken', "'Taken' already exists"],
    'same slug' => ['Taken!', "'taken' already exists"],
]);

it('finds by slug or name and lists by name', function () {
    foreach (['beta', 'Alpha', 'Gamma'] as $name) {
        $this->store->create($this->store->prepare($name));
    }

    expect($this->store->resolve('ALPHA')->slug)->toBe('alpha')
        ->and(array_map(fn (ContainerConfig $c) => $c->name, $this->store->all()))->toBe(['Alpha', 'beta', 'Gamma'])
        ->and($this->store->find('../etc'))->toBeNull()
        ->and($this->store->resolve(''))->toBeNull();
});

it('skips configs that are damaged or inconsistent', function () {
    $this->store->create($this->store->prepare('Good'));
    $this->store->create($this->store->prepare('Bad'));
    $path = app(ContainerPaths::class)->config('bad');

    file_put_contents($path, '{nope');
    expect($this->store->find('bad'))->toBeNull()->and($this->store->all())->toHaveCount(1);

    // Says it uses the keyring but carries no seal.
    $data = json_decode(file_get_contents(app(ContainerPaths::class)->config('good')), true);
    file_put_contents($path, json_encode(['protection' => 'keyring'] + $data));
    expect($this->store->find('bad'))->toBeNull();
});

it('trusts the folder over the kind in the file', function () {
    $this->store->create($this->store->prepare('Sneaky'));
    $path = app(ContainerPaths::class)->config('sneaky');
    file_put_contents($path, json_encode(['kind' => 'space'] + json_decode(file_get_contents($path), true)));

    expect($this->store->find('sneaky')->kind)->toBe(ContainerKind::Project);
});

it('keeps the links on disk when a space is saved without writing links', function () {
    $space = $this->store->prepare('Team', ContainerKind::Space);
    $this->store->create($space);
    $this->store->save($space->withLinks([new SpaceLink('p1', LinkMode::Write, 'now')]), writeLinks: true);

    $this->store->save($space->withModule(ModuleId::Memory, true));

    $saved = $this->store->find('team', ContainerKind::Space);
    expect($saved->links)->toHaveCount(1)->and($saved->links[0]->mode)->toBe(LinkMode::Write)
        ->and($saved->moduleEnabled(ModuleId::Memory))->toBeTrue();
});

it('removes vault generations the config no longer points to', function () {
    $config = $this->store->prepare('Old');
    $this->store->create($config);
    mkdir("{$this->home}/projects/old/vault.2");
    $config = $config->withProtection(Protection::None, null, null, null, 2);
    $this->store->save($config);

    $this->store->pruneVaultGenerations($config);

    expect(is_dir("{$this->home}/projects/old/vault.1"))->toBeFalse()->and(is_dir("{$this->home}/projects/old/vault.2"))->toBeTrue();
});

it('refuses a config that does not match its protection', function () {
    $config = $this->store->prepare('X');

    expect(fn () => $config->withProtection(Protection::Keyring, null, null, null))->toThrow(InvalidArgumentException::class, 'keyring seal')
        ->and(fn () => $config->withProtection(Protection::Own, null, null, null))->toThrow(InvalidArgumentException::class, 'unlock records')
        ->and(fn () => $config->withLinks([new SpaceLink('p', LinkMode::Read, 'now')]))->toThrow(InvalidArgumentException::class, 'Only a space');
});
