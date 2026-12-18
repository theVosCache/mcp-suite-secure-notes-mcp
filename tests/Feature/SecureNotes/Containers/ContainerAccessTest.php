<?php

declare(strict_types=1);

use App\SecureNotes\Actions\Containers\CreateContainer;
use App\SecureNotes\Actions\Containers\OpenContainer;
use App\SecureNotes\Actions\Containers\UnlockContainer;
use App\SecureNotes\Actions\Keyring\CreateKeyring;
use App\SecureNotes\Containers\ContainerPaths;
use App\SecureNotes\Crypto\Unlock\UnlockCredentials;
use App\SecureNotes\Crypto\Vault\ItemId;
use App\SecureNotes\Enums\ContainerKind;
use App\SecureNotes\Enums\Protection;
use App\SecureNotes\Exceptions\InvalidCredentials;
use App\SecureNotes\Exceptions\KeyringUnavailable;
use App\SecureNotes\Exceptions\SessionLocked;

beforeEach(function () {
    $this->home = useTemporaryHome();
    $this->create = app(CreateContainer::class);
    $this->open = app(OpenContainer::class);
});

function writeItem($session, string $text): string
{
    $id = ItemId::generate();
    $session->vault()->write($id, $text);

    return $id;
}

it('opens a project without a password right away and stores plain items', function () {
    $config = $this->create->execute('Plain', ContainerKind::Project, Protection::None)['config'];
    $session = $this->open->execute($config);
    $id = writeItem($session, 'hello');

    expect($session->isLocked())->toBeFalse()
        ->and(file_get_contents("{$this->home}/projects/plain/vault.1/{$id}"))->toBe('hello');
});

it('creates a keyring project without any password, and the keyring opens it', function () {
    app(CreateKeyring::class)->execute('correct horse');
    $result = $this->create->execute('Work', ContainerKind::Project, Protection::Keyring);
    $config = $result['config'];

    expect($result['recovery_key'])->toBeNull()
        ->and($config->protection)->toBe(Protection::Keyring)
        ->and($config->keypair)->not->toBeNull()
        ->and($config->encryption)->toBeNull();

    $session = $this->open->execute($config);
    expect($session->isLocked())->toBeTrue()->and(fn () => $session->vault()->ids())->toThrow(SessionLocked::class);

    app(UnlockContainer::class)->execute($session, UnlockCredentials::typed('correct horse'));
    $id = writeItem($session, 'secret note');

    expect($session->isLocked())->toBeFalse()
        ->and(file_get_contents("{$this->home}/projects/work/vault.1/{$id}"))->toStartWith('SNV1')->not->toContain('secret note')
        ->and($session->vault()->read($id))->toBe('secret note');
});

it('needs a keyring to create a keyring project', function () {
    expect(fn () => $this->create->execute('Work', ContainerKind::Project, Protection::Keyring))->toThrow(KeyringUnavailable::class);
});

it('locks, wipes the key and unlocks again', function () {
    app(CreateKeyring::class)->execute('correct horse');
    $config = $this->create->execute('Work', ContainerKind::Project, Protection::Keyring)['config'];
    $session = $this->open->execute($config, UnlockCredentials::typed('correct horse'));
    $id = writeItem($session, 'note');

    $session->lock();
    expect($session->isLocked())->toBeTrue()->and($session->masterKey())->toBeNull()
        ->and(fn () => $session->vault()->read($id))->toThrow(SessionLocked::class)
        ->and(fn () => app(UnlockContainer::class)->execute($session, UnlockCredentials::typed('wrong password')))->toThrow(InvalidCredentials::class);

    app(UnlockContainer::class)->execute($session, UnlockCredentials::typed('correct horse'));
    expect($session->vault()->read($id))->toBe('note');
});

it('gives a project with its own password a recovery key, and the keyring cannot open it', function () {
    app(CreateKeyring::class)->execute('correct horse');
    $result = $this->create->execute('Private', ContainerKind::Project, Protection::Own, 'own secret');

    expect($result['recovery_key'])->toMatch('/^([0-9A-F]{8}-){7}[0-9A-F]{8}$/')
        ->and($result['config']->keyring)->toBeNull();

    expect(fn () => $this->open->execute($result['config'], UnlockCredentials::typed('correct horse')))->toThrow(InvalidCredentials::class);

    $session = $this->open->execute($result['config'], UnlockCredentials::typed($result['recovery_key']));
    expect($session->isLocked())->toBeFalse();
});

it('needs a password for its own protection', function () {
    expect(fn () => $this->create->execute('Private', ContainerKind::Project, Protection::Own))->toThrow(InvalidArgumentException::class, 'password is required');
});

it('refuses a project sealed to another keyring', function () {
    app(CreateKeyring::class)->execute('correct horse');
    $config = $this->create->execute('Work', ContainerKind::Project, Protection::Keyring)['config'];

    unlink(app(ContainerPaths::class)->keyring());
    app(CreateKeyring::class)->execute('correct horse');

    expect(fn () => $this->open->execute($config, UnlockCredentials::typed('correct horse')))->toThrow(KeyringUnavailable::class, 'another keyring');
});

it('closes a session so that neither it nor its old vault can decrypt anything', function () {
    $config = app(CreateContainer::class)->execute('Closing', ContainerKind::Project, Protection::Own, password: 'own password')['config'];
    $session = app(OpenContainer::class)->execute($config, UnlockCredentials::typed('own password'));
    $id = ItemId::generate();
    $session->vault()->write($id, 'secret note');
    $vault = $session->vault();

    $session->close();

    expect($session->isLocked())->toBeTrue()
        ->and($session->masterKey())->toBeNull()
        ->and(fn () => $session->vault()->read($id))->toThrow(SessionLocked::class)
        ->and(fn () => $vault->read($id))->toThrow(SessionLocked::class)
        ->and(fn () => $vault->write($id, 'more'))->toThrow(SessionLocked::class)
        ->and(fn () => $vault->delete($id))->toThrow(SessionLocked::class)
        ->and(fn () => $vault->ids())->toThrow(SessionLocked::class)
        ->and(fn () => $vault->version())->toThrow(SessionLocked::class)
        ->and(fn () => $vault->read(ItemId::generate()))->toThrow(SessionLocked::class)
        ->and(app(OpenContainer::class)->execute($config, UnlockCredentials::typed('own password'))->vault()->read($id))->toBe('secret note');
});

it('wipes the old vault when locking, so a kept reference to it refuses too', function () {
    $config = app(CreateContainer::class)->execute('Locking', ContainerKind::Project, Protection::Own, password: 'own password')['config'];
    $session = app(OpenContainer::class)->execute($config, UnlockCredentials::typed('own password'));
    $id = ItemId::generate();
    $session->vault()->write($id, 'secret note');
    $vault = $session->vault();

    $session->lock();

    expect($session->isLocked())->toBeTrue()
        ->and(fn () => $vault->read($id))->toThrow(SessionLocked::class)
        ->and(fn () => $vault->delete($id))->toThrow(SessionLocked::class)
        ->and(app(OpenContainer::class)->execute($config, UnlockCredentials::typed('own password'))->vault()->read($id))->toBe('secret note');
});
