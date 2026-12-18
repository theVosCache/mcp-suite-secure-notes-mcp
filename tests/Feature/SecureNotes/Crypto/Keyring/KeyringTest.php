<?php

declare(strict_types=1);

use App\SecureNotes\Actions\Keyring\ChangeKeyringPassword;
use App\SecureNotes\Actions\Keyring\CreateKeyring;
use App\SecureNotes\Containers\ContainerPaths;
use App\SecureNotes\Crypto\CryptoService;
use App\SecureNotes\Crypto\Keyring\Keyring;
use App\SecureNotes\Crypto\Unlock\UnlockCredentials;
use App\SecureNotes\Data\KeyringSeal;
use App\SecureNotes\Exceptions\InvalidCredentials;
use App\SecureNotes\Exceptions\KeyringUnavailable;

beforeEach(function () {
    $this->home = useTemporaryHome();
    $this->keyring = app(Keyring::class);
});

it('creates one keyring with a password and a recovery key, and no secret in plain text', function () {
    $recovery = app(CreateKeyring::class)->execute('correct horse');
    $file = file_get_contents(app(ContainerPaths::class)->keyring());
    $data = json_decode($file, true);

    expect($recovery)->toMatch('/^([0-9A-F]{8}-){7}[0-9A-F]{8}$/')
        ->and($data['version'])->toBe(2)
        ->and(array_column($data['encryption']['unlock'], 'type'))->toBe(['password', 'recovery'])
        ->and($data['keypair'])->toHaveKeys(['public', 'sealed_secret'])
        ->and($file)->not->toContain('correct horse')
        ->and(fn () => app(CreateKeyring::class)->execute('another one'))->toThrow(KeyringUnavailable::class, 'already');
});

it('refuses a short password', function () {
    expect(fn () => app(CreateKeyring::class)->execute('short'))->toThrow(InvalidArgumentException::class, 'at least 8');
});

it('seals a key without unlocking and opens it with the password or the recovery key', function () {
    $recovery = app(CreateKeyring::class)->execute('correct horse');
    $masterKey = app(CryptoService::class)->randomKey();
    $seal = $this->keyring->seal($masterKey);

    $byPassword = $this->keyring->unlock(UnlockCredentials::typed('correct horse'));
    $byRecovery = $this->keyring->unlock(UnlockCredentials::typed(strtolower($recovery)));

    expect($byPassword->unseal($seal))->toBe($masterKey)
        ->and($byRecovery->unseal($seal))->toBe($masterKey)
        ->and(fn () => $this->keyring->unlock(UnlockCredentials::typed('wrong password')))->toThrow(InvalidCredentials::class);
});

it('opens nothing after it is wiped, and nothing sealed to another keyring', function () {
    app(CreateKeyring::class)->execute('correct horse');
    $seal = $this->keyring->seal(app(CryptoService::class)->randomKey());
    $unlocked = $this->keyring->unlock(UnlockCredentials::typed('correct horse'));

    $other = new KeyringSeal('another-id', $seal->sealedMasterKey);
    expect($unlocked->unseal($other))->toBeNull();

    $unlocked->wipe();
    expect($unlocked->isWiped())->toBeTrue()->and($unlocked->unseal($seal))->toBeNull();
});

it('changes the password without touching what is sealed to it', function () {
    app(CreateKeyring::class)->execute('correct horse');
    $masterKey = app(CryptoService::class)->randomKey();
    $seal = $this->keyring->seal($masterKey);

    app(ChangeKeyringPassword::class)->execute(UnlockCredentials::typed('correct horse'), 'battery staple');

    expect(fn () => $this->keyring->unlock(UnlockCredentials::typed('correct horse')))->toThrow(InvalidCredentials::class)
        ->and($this->keyring->unlock(UnlockCredentials::typed('battery staple'))->unseal($seal))->toBe($masterKey)
        ->and(fn () => app(ChangeKeyringPassword::class)->execute(UnlockCredentials::typed('nope nope'), 'whatever1'))->toThrow(InvalidCredentials::class);
});

it('says so when there is no keyring or it is damaged', function () {
    expect(fn () => $this->keyring->seal('x'))->toThrow(KeyringUnavailable::class, 'keyring:create');

    file_put_contents(app(ContainerPaths::class)->keyring(), '{broken');
    expect(fn () => $this->keyring->unlock(UnlockCredentials::typed('whatever1')))->toThrow(KeyringUnavailable::class, 'cannot be read');
});

it('refuses to unlock or verify a keyring whose public key in keyring.json was swapped', function () {
    app(CreateKeyring::class)->execute('correct horse');
    $path = app(ContainerPaths::class)->keyring();
    $data = json_decode((string) file_get_contents($path), true);
    $data['keypair']['public'] = base64_encode(app(CryptoService::class)->generateKeypair()['public']);
    file_put_contents($path, json_encode($data));
    app()->forgetInstance(Keyring::class);
    $keyring = app(Keyring::class);

    expect(fn () => $keyring->unlock(UnlockCredentials::typed('correct horse')))->toThrow(KeyringUnavailable::class, 'does not belong to the keyring')
        ->and(fn () => $keyring->verify(UnlockCredentials::typed('correct horse')))->toThrow(KeyringUnavailable::class, 'does not belong to the keyring');
});
