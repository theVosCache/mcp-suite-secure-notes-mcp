<?php

declare(strict_types=1);

use App\SecureNotes\Actions\Containers\ChangeOwnPassword;
use App\SecureNotes\Actions\Containers\ChangeProtection;
use App\SecureNotes\Actions\Containers\CreateContainer;
use App\SecureNotes\Actions\Containers\OpenContainer;
use App\SecureNotes\Actions\HardwareKeys\AddHardwareKey;
use App\SecureNotes\Actions\HardwareKeys\AllowKeyOrPassword;
use App\SecureNotes\Actions\HardwareKeys\RemoveHardwareKey;
use App\SecureNotes\Actions\HardwareKeys\RequireKeyWithPassword;
use App\SecureNotes\Actions\Keyring\ChangeKeyringPassword;
use App\SecureNotes\Actions\Keyring\CreateKeyring;
use App\SecureNotes\Containers\ContainerPaths;
use App\SecureNotes\Containers\ContainerStore;
use App\SecureNotes\Containers\OwnRecords;
use App\SecureNotes\Crypto\Keyring\Keyring;
use App\SecureNotes\Crypto\Keyring\KeyringStore;
use App\SecureNotes\Crypto\Unlock\Fido2\Fido2Runner;
use App\SecureNotes\Crypto\Unlock\UnlockCredentials;
use App\SecureNotes\Crypto\Unlock\UnlockRecords;
use App\SecureNotes\Crypto\Vault\ItemId;
use App\SecureNotes\Data\EncryptionConfig;
use App\SecureNotes\Data\KdfParams;
use App\SecureNotes\Enums\ContainerKind;
use App\SecureNotes\Enums\Protection;
use App\SecureNotes\Enums\UnlockMethodType;
use App\SecureNotes\Enums\UnlockPolicy;
use App\SecureNotes\Exceptions\HardwareKeyUnavailable;
use App\SecureNotes\Exceptions\InvalidCredentials;
use Tests\Support\FakeFido2Runner;

const PASSWORD = 'correct horse battery';

beforeEach(function () {
    useTemporaryHome();
    $this->key = new FakeFido2Runner;
    app()->instance(Fido2Runner::class, $this->key);

    $this->recovery = app(CreateKeyring::class)->execute(PASSWORD);
    $config = app(CreateContainer::class)->execute('Acme', ContainerKind::Project, Protection::Keyring)['config'];
    $session = app(OpenContainer::class)->execute($config, UnlockCredentials::typed(PASSWORD));
    $this->item = ItemId::generate();
    $session->vault()->write($this->item, 'Secret plan');
});

/**
 * The keyring's records, unlocked with the recovery key so the key is not touched.
 */
function keyringRecords($test): UnlockRecords
{
    return app(Keyring::class)->records(UnlockCredentials::typed($test->recovery));
}

/**
 * Open the keyring project again with what the user offers and read the item.
 */
function reopen($test, ?string $typed = null, bool $hardware = false): ?string
{
    $session = app(OpenContainer::class)->execute(app(ContainerStore::class)->find('acme'), new UnlockCredentials($typed, $hardware));

    return $session->vault()->read($test->item);
}

function keyringPolicy(): UnlockPolicy
{
    return app(KeyringStore::class)->get()->encryption->policy();
}

it('starts as password only', function () {
    expect(keyringPolicy())->toBe(UnlockPolicy::PasswordOnly)
        ->and(reopen($this, PASSWORD))->toBe('Secret plan');
});

it('lets a hardware key open the keyring next to the password (password OR key)', function () {
    app(AddHardwareKey::class)->execute(keyringRecords($this), 'Desk YubiKey', true);

    expect(keyringPolicy())->toBe(UnlockPolicy::PasswordOrKey)
        ->and(reopen($this, hardware: true))->toBe('Secret plan')
        ->and(reopen($this, PASSWORD))->toBe('Secret plan')
        ->and(reopen($this, $this->recovery))->toBe('Secret plan');

    $record = app(KeyringStore::class)->get()->encryption->keys()[0];
    $file = file_get_contents(app(ContainerPaths::class)->keyring());

    expect($record['label'])->toBe('Desk YubiKey')
        ->and($record['uv'])->toBeTrue()
        ->and($file)->not->toContain(base64_encode($this->key->credentials[$record['credential_id']]));
});

it('asks for the key twice when enrolling, and passes on whether the PIN is required', function () {
    app(AddHardwareKey::class)->execute(keyringRecords($this), 'Touch only', false);

    expect($this->key->calls)->toBe([['call' => 'make', 'uv' => false], ['call' => 'assert', 'uv' => false]])
        ->and(app(KeyringStore::class)->get()->encryption->keys()[0]['uv'])->toBeFalse();

    reopen($this, hardware: true);

    expect($this->key->touches())->toBe(3)->and($this->key->calls[2])->toBe(['call' => 'assert', 'uv' => false]);
});

it('supports several keys, and removing one keeps the others working', function () {
    app(AddHardwareKey::class)->execute(keyringRecords($this), 'Desk', true);
    app(AddHardwareKey::class)->execute(keyringRecords($this), 'Spare', true);
    $keys = app(KeyringStore::class)->get()->encryption->keys();

    expect($keys)->toHaveCount(2)->and(reopen($this, hardware: true))->toBe('Secret plan');

    app(RemoveHardwareKey::class)->execute(keyringRecords($this), $keys[0]['id']);
    expect(reopen($this, hardware: true))->toBe('Secret plan');

    app(RemoveHardwareKey::class)->execute(keyringRecords($this), $keys[1]['id']);
    expect(keyringPolicy())->toBe(UnlockPolicy::PasswordOnly)
        ->and(fn () => reopen($this, hardware: true))->toThrow(InvalidCredentials::class)
        ->and(reopen($this, PASSWORD))->toBe('Secret plan');
});

it('does not open with the wrong key, a missing key or missing tools, and says why', function () {
    app(AddHardwareKey::class)->execute(keyringRecords($this), 'Desk', true);

    $this->key->swapKey();
    expect(fn () => reopen($this, hardware: true))->toThrow(HardwareKeyUnavailable::class, 'not the key');

    $this->key->present = false;
    expect(fn () => reopen($this, hardware: true))->toThrow(HardwareKeyUnavailable::class, 'No security key found');

    $this->key->present = true;
    $this->key->toolsInstalled = false;
    expect(fn () => reopen($this, hardware: true))->toThrow(HardwareKeyUnavailable::class, 'brew install libfido2');

    $this->key->toolsInstalled = true;
    $this->key->timeOutNextTouch = true;
    expect(fn () => reopen($this, hardware: true))->toThrow(HardwareKeyUnavailable::class, 'not touched in time')
        ->and(reopen($this, PASSWORD))->toBe('Secret plan');
});

it('leaves the keyring untouched when the key cannot be enrolled', function () {
    $before = file_get_contents(app(ContainerPaths::class)->keyring());
    $this->key->present = false;

    expect(fn () => app(AddHardwareKey::class)->execute(keyringRecords($this), 'Desk', true))->toThrow(HardwareKeyUnavailable::class)
        ->and(file_get_contents(app(ContainerPaths::class)->keyring()))->toBe($before);
});

it('never wakes the key for a typed password or recovery key in password OR key mode', function () {
    app(AddHardwareKey::class)->execute(keyringRecords($this), 'Desk', true);
    $touches = $this->key->touches();

    reopen($this, PASSWORD);
    reopen($this, $this->recovery);

    expect($this->key->touches())->toBe($touches);
});

it('requires password AND key, and neither alone opens the keyring', function () {
    app(AddHardwareKey::class)->execute(keyringRecords($this), 'Old key', true);
    app(RequireKeyWithPassword::class)->execute(keyringRecords($this), PASSWORD, 'Desk', true);
    $encryption = app(KeyringStore::class)->get()->encryption;

    expect($encryption->policy())->toBe(UnlockPolicy::PasswordAndKey)
        ->and($encryption->has(UnlockMethodType::Password))->toBeFalse()
        ->and($encryption->has(UnlockMethodType::Fido2))->toBeFalse()
        ->and($encryption->has(UnlockMethodType::Recovery))->toBeTrue()
        ->and(reopen($this, PASSWORD))->toBe('Secret plan');

    $this->key->present = false;
    expect(fn () => reopen($this, PASSWORD))->toThrow(HardwareKeyUnavailable::class, 'No security key found');

    $this->key->present = true;
    expect(fn () => reopen($this, hardware: true))->toThrow(InvalidCredentials::class)
        ->and(fn () => reopen($this, 'not the password'))->toThrow(InvalidCredentials::class);
});

it('reuses the key that is already set up instead of creating a second credential', function () {
    app(AddHardwareKey::class)->execute(keyringRecords($this), 'Desk YubiKey', true);
    $this->key->calls = [];

    app(RequireKeyWithPassword::class)->execute(keyringRecords($this), PASSWORD, '', false);
    $record = app(KeyringStore::class)->get()->encryption->keys()[0];

    expect(count($this->key->credentials))->toBe(1)
        ->and($this->key->calls)->toBe([['call' => 'assert', 'uv' => true]])
        ->and($record['label'])->toBe('Desk YubiKey');
});

it('opens a password AND key keyring with the recovery key and no touch', function () {
    app(RequireKeyWithPassword::class)->execute(keyringRecords($this), PASSWORD, 'Desk', true);
    $touches = $this->key->touches();
    $this->key->present = false;

    expect(reopen($this, $this->recovery))->toBe('Secret plan')->and($this->key->touches())->toBe($touches);
});

it('checks the current password before requiring a key', function () {
    $before = app(KeyringStore::class)->get()->encryption->toArray();

    expect(fn () => app(RequireKeyWithPassword::class)->execute(keyringRecords($this), 'a different password', 'Desk', true))->toThrow(InvalidCredentials::class)
        ->and(app(KeyringStore::class)->get()->encryption->toArray())->toBe($before);
});

it('changes the keyring password in password AND key mode, which needs the key', function () {
    app(RequireKeyWithPassword::class)->execute(keyringRecords($this), PASSWORD, 'Desk', true);

    $this->key->present = false;
    expect(fn () => app(ChangeKeyringPassword::class)->execute(UnlockCredentials::typed($this->recovery), 'a brand new password'))->toThrow(HardwareKeyUnavailable::class);

    $this->key->present = true;
    app(ChangeKeyringPassword::class)->execute(UnlockCredentials::typed($this->recovery), 'a brand new password');

    expect(reopen($this, 'a brand new password'))->toBe('Secret plan')
        ->and(fn () => reopen($this, PASSWORD))->toThrow(InvalidCredentials::class)
        ->and(keyringPolicy())->toBe(UnlockPolicy::PasswordAndKey);
});

it('switches from password AND key back to password OR key with one touch', function () {
    app(RequireKeyWithPassword::class)->execute(keyringRecords($this), PASSWORD, 'Desk', true);

    expect(fn () => app(AllowKeyOrPassword::class)->execute(keyringRecords($this), 'wrong password!'))->toThrow(InvalidCredentials::class);

    $this->key->calls = [];
    app(AllowKeyOrPassword::class)->execute(keyringRecords($this), PASSWORD);

    expect($this->key->touches())->toBe(1)
        ->and(keyringPolicy())->toBe(UnlockPolicy::PasswordOrKey)
        ->and(reopen($this, hardware: true))->toBe('Secret plan')
        ->and(reopen($this, PASSWORD))->toBe('Secret plan');
});

it('goes back to password only when the key is removed from password AND key mode', function () {
    app(RequireKeyWithPassword::class)->execute(keyringRecords($this), PASSWORD, 'Desk', true);
    $id = app(KeyringStore::class)->get()->encryption->keys()[0]['id'];

    expect(fn () => app(RemoveHardwareKey::class)->execute(keyringRecords($this), $id, 'wrong password!'))->toThrow(InvalidCredentials::class);

    app(RemoveHardwareKey::class)->execute(keyringRecords($this), $id, PASSWORD);
    $this->key->present = false;

    expect(keyringPolicy())->toBe(UnlockPolicy::PasswordOnly)->and(reopen($this, PASSWORD))->toBe('Secret plan');
});

it('refuses transitions that do not make sense', function () {
    expect(fn () => app(AllowKeyOrPassword::class)->execute(keyringRecords($this), PASSWORD))->toThrow(InvalidArgumentException::class)
        ->and(fn () => app(RemoveHardwareKey::class)->execute(keyringRecords($this), 'nope'))->toThrow(InvalidArgumentException::class, 'not found')
        ->and(fn () => app(RemoveHardwareKey::class)->execute(keyringRecords($this), 'password'))->toThrow(InvalidArgumentException::class, 'not found')
        ->and(fn () => app(AddHardwareKey::class)->execute(keyringRecords($this), str_repeat('k', 41), true))->toThrow(InvalidArgumentException::class, '40');

    app(RequireKeyWithPassword::class)->execute(keyringRecords($this), PASSWORD, 'Desk', true);

    expect(fn () => app(AddHardwareKey::class)->execute(keyringRecords($this), 'Spare', true))->toThrow(InvalidArgumentException::class, 'password AND key')
        ->and(fn () => app(RequireKeyWithPassword::class)->execute(keyringRecords($this), PASSWORD, 'Again', true))->toThrow(InvalidArgumentException::class, 'already');
});

it('works the same for a project with its own password, and not for a keyring or plain one', function () {
    $result = app(CreateContainer::class)->execute('Private', ContainerKind::Project, Protection::Own, 'own password');
    $session = app(OpenContainer::class)->execute($result['config'], UnlockCredentials::typed('own password'));

    app(AddHardwareKey::class)->execute(new OwnRecords($session, app(ContainerStore::class)), 'Desk', true);
    app(RequireKeyWithPassword::class)->execute(new OwnRecords($session, app(ContainerStore::class)), 'own password', '', true);
    app(ChangeOwnPassword::class)->execute($session, 'new own password');

    $config = app(ContainerStore::class)->find('private');
    expect($config->encryption->policy())->toBe(UnlockPolicy::PasswordAndKey)
        ->and(app(OpenContainer::class)->execute($config, UnlockCredentials::typed('new own password'))->isLocked())->toBeFalse()
        ->and(keyringPolicy())->toBe(UnlockPolicy::PasswordOnly);

    $keyringProject = app(OpenContainer::class)->execute(app(ContainerStore::class)->find('acme'), UnlockCredentials::typed(PASSWORD));
    expect(fn () => new OwnRecords($keyringProject, app(ContainerStore::class)))->toThrow(InvalidArgumentException::class, 'through the keyring');

    app(ChangeProtection::class)->execute($session, Protection::None);
    expect(fn () => new OwnRecords($session, app(ContainerStore::class)))->toThrow(InvalidArgumentException::class);
});

it('keeps old records without an id working and replaces records by id', function () {
    $legacy = new EncryptionConfig(new KdfParams(1, 8192), [['type' => 'password', 'salt' => 'a', 'wrapped' => 'b']]);
    $updated = $legacy->withRecord(UnlockMethodType::Password, ['salt' => 'c', 'wrapped' => 'd']);

    expect($updated->unlock)->toHaveCount(1)->and($updated->unlock[0]['id'])->toBe('password');

    $twoKeys = $updated
        ->withRecord(UnlockMethodType::Fido2, ['id' => 'aaaa', 'label' => 'One'])
        ->withRecord(UnlockMethodType::Fido2, ['id' => 'bbbb', 'label' => 'Two'])
        ->withRecord(UnlockMethodType::Fido2, ['id' => 'aaaa', 'label' => 'One renamed']);

    expect($twoKeys->keys())->toHaveCount(2)
        ->and($twoKeys->record('aaaa')['label'])->toBe('One renamed')
        ->and($twoKeys->policy())->toBe(UnlockPolicy::PasswordOrKey)
        ->and($twoKeys->withoutType(UnlockMethodType::Fido2)->policy())->toBe(UnlockPolicy::PasswordOnly);
});
