<?php

declare(strict_types=1);

use App\SecureNotes\Actions\Containers\ChangeOwnPassword;
use App\SecureNotes\Actions\Containers\ChangeProtection;
use App\SecureNotes\Actions\Containers\CreateContainer;
use App\SecureNotes\Actions\Containers\OpenContainer;
use App\SecureNotes\Actions\Keyring\CreateKeyring;
use App\SecureNotes\Containers\ContainerStore;
use App\SecureNotes\Containers\Keypairs;
use App\SecureNotes\Crypto\Unlock\UnlockCredentials;
use App\SecureNotes\Crypto\Vault\ItemId;
use App\SecureNotes\Enums\ContainerKind;
use App\SecureNotes\Enums\Protection;
use App\SecureNotes\Exceptions\InvalidCredentials;

beforeEach(function () {
    $this->home = useTemporaryHome();
    app(CreateKeyring::class)->execute('correct horse');
    $this->open = app(OpenContainer::class);
    $this->change = app(ChangeProtection::class);
});

function projectWithItems(Protection $protection, ?string $password = null): array
{
    $config = app(CreateContainer::class)->execute('Acme', ContainerKind::Project, $protection, $password)['config'];
    $credentials = match ($protection) {
        Protection::None => null,
        Protection::Keyring => UnlockCredentials::typed('correct horse'),
        Protection::Own => UnlockCredentials::typed($password),
    };
    $session = app(OpenContainer::class)->execute($config, $credentials);
    $ids = [ItemId::generate(), ItemId::generate()];
    foreach ($ids as $i => $id) {
        $session->vault()->write($id, "item {$i}");
    }

    return [$session, $ids];
}

it('moves a plain project to the keyring, then its own password, then back to plain', function () {
    [$session, $ids] = projectWithItems(Protection::None);

    $this->change->execute($session, Protection::Keyring);
    $config = app(ContainerStore::class)->find('acme');
    expect($config->protection)->toBe(Protection::Keyring)->and($config->vaultGeneration)->toBe(2)
        ->and(is_dir("{$this->home}/projects/acme/vault.1"))->toBeFalse()
        ->and(file_get_contents("{$this->home}/projects/acme/vault.2/{$ids[0]}"))->toStartWith('SNV1');

    $reopened = $this->open->execute($config, UnlockCredentials::typed('correct horse'));
    expect($reopened->vault()->read($ids[1]))->toBe('item 1');

    $recovery = $this->change->execute($reopened, Protection::Own, 'own password');
    $config = app(ContainerStore::class)->find('acme');
    expect($recovery)->not->toBeNull()->and($config->keyring)->toBeNull()
        ->and(fn () => $this->open->execute($config, UnlockCredentials::typed('correct horse')))->toThrow(InvalidCredentials::class);

    $own = $this->open->execute($config, UnlockCredentials::typed('own password'));
    $this->change->execute($own, Protection::None);
    $config = app(ContainerStore::class)->find('acme');

    expect($config->keypair)->toBeNull()->and($config->encryption)->toBeNull()
        ->and(file_get_contents("{$this->home}/projects/acme/vault.4/{$ids[0]}"))->toBe('item 0');
});

it('keeps the keypair across protection changes', function () {
    [$session] = projectWithItems(Protection::Keyring);
    $public = $session->config()->keypair->public;

    $this->change->execute($session, Protection::Own, 'own password');

    expect($session->config()->keypair->public)->toBe($public)
        ->and(app(Keypairs::class)->secretKey($session->config()->keypair, $session->masterKey()))->not->toBeNull();
});

it('refuses a locked container, the same protection and own without a password', function () {
    [$session] = projectWithItems(Protection::Keyring);

    expect(fn () => $this->change->execute($session, Protection::Keyring))->toThrow(InvalidArgumentException::class, 'already uses')
        ->and(fn () => $this->change->execute($session, Protection::Own))->toThrow(InvalidArgumentException::class, 'password is required');

    $session->lock();
    expect(fn () => $this->change->execute($session, Protection::None))->toThrow(InvalidArgumentException::class, 'Unlock it first');
});

it('changes its own password without touching the vault', function () {
    [$session, $ids] = projectWithItems(Protection::Own, 'own password');
    $before = file_get_contents("{$this->home}/projects/acme/vault.1/{$ids[0]}");

    app(ChangeOwnPassword::class)->execute($session, 'new password');
    $config = app(ContainerStore::class)->find('acme');

    expect(file_get_contents("{$this->home}/projects/acme/vault.1/{$ids[0]}"))->toBe($before)
        ->and(fn () => $this->open->execute($config, UnlockCredentials::typed('own password')))->toThrow(InvalidCredentials::class)
        ->and($this->open->execute($config, UnlockCredentials::typed('new password'))->vault()->read($ids[0]))->toBe('item 0');
});
