<?php

declare(strict_types=1);

use App\SecureNotes\Actions\HardwareKeys\AddHardwareKey;
use App\SecureNotes\Actions\HardwareKeys\RequireKeyWithPassword;
use App\SecureNotes\Client\KeyringEditor;
use App\SecureNotes\Client\OwnRecords;
use App\SecureNotes\Crypto\Keyring\Keyring;
use App\SecureNotes\Crypto\Unlock\Fido2\Fido2Runner;
use App\SecureNotes\Crypto\Unlock\PinHandover;
use App\SecureNotes\Crypto\Unlock\UnlockCredentials;
use App\SecureNotes\Tui\Dashboard\DashboardData;
use App\SecureNotes\Tui\Dashboard\DashboardScreen;
use App\SecureNotes\Tui\Launch\Launcher;
use App\SecureNotes\Tui\Launch\ProcessLaunchRunner;
use App\SecureNotes\Tui\Viewer\ViewerData;
use App\SecureNotes\Tui\Viewer\ViewerScreen;
use PhpTui\Term\Event\CharKeyEvent;
use PhpTui\Term\KeyCode;
use PhpTui\Term\KeyModifiers;
use Tests\Support\FailingBackend;
use Tests\Support\FakeFido2Runner;
use Tests\Support\InProcess;
use Tests\Support\InProcessBackend;
use TheVosCache\McpSuite\Tui\Lock\StageLight;
use TheVosCache\McpSuite\Tui\Notifier;
use TheVosCache\McpSuite\Tui\TabbedViewer;
use TheVosCache\McpSuite\Tui\Testing\Keys;
use TheVosCache\McpSuite\Tui\Testing\Render;

beforeEach(function (): void {
    $this->key = new FakeFido2Runner;
    app()->instance(Fido2Runner::class, $this->key);
    $this->svc = new InProcess;
    $this->cli = $this->svc->client('cli');
    $this->recovery = (new KeyringEditor($this->cli))->create('keyring password');
    $this->cli->call('container.create', ['name' => 'Acme', 'kind' => 'project', 'protection' => 'keyring']);
    $this->cli->call('container.create', ['name' => 'Team', 'kind' => 'space', 'protection' => 'keyring']);
    /** @var list<string|null> what was printed on the normal terminal before work ran there */
    $this->terminal = [];
    $this->suspend = function (Closure $work, ?string $notice = null): mixed {
        $this->terminal[] = $notice;

        return $work();
    };
});

function lockedDashboard(object $test, int $idleLockSeconds = 1800): TabbedViewer
{
    $data = new DashboardData(new InProcessBackend($test->svc->client('dashboard')));

    return DashboardScreen::viewer($data, new Launcher(new ProcessLaunchRunner, $test->home), $test->suspend, null, $idleLockSeconds);
}

/** @return array{TabbedViewer, ViewerData} */
function lockedViewer(object $test, string $kind = 'project', string $slug = 'acme', int $idleLockSeconds = 1800): array
{
    $data = new ViewerData(new InProcessBackend($test->svc->client('viewer')), $kind, $slug, notifier: new Notifier(fn (string $out) => null));
    $data->open();

    return [ViewerScreen::viewer($data, $test->suspend, null, $idleLockSeconds), $data];
}

/** The two screens that open with the keyring. */
function screenOf(object $test, string $which): TabbedViewer
{
    return $which === 'dashboard' ? lockedDashboard($test) : lockedViewer($test)[0];
}

function addKey(bool $pin): void
{
    app(AddHardwareKey::class)->execute(app(Keyring::class)->records(UnlockCredentials::typed('keyring password')), 'Desk', $pin);
}

/** Runs the stages up to the pause with every light green, and returns the results. */
function stageResults(TabbedViewer $viewer): array
{
    $details = [];
    for ($i = 0; $i < 10 && $viewer->lockScreen()->isBusy(); $i++) {
        $viewer->tick();
        $stages = $viewer->lockScreen()->stages();
        if (array_unique(array_column($stages, 'light'), SORT_REGULAR) === [StageLight::Green]) {
            $details = array_column($stages, 'detail');
        }
    }

    return $details;
}

it('draws the dashboard\'s lock screen with its own name, stages and hint', function (): void {
    $text = Render::text(lockedDashboard($this)->build(), 110, 30);

    expect($text)->toContain('Locked')->toContain('securenotes dashboard is locked')->toContain('Enter the password to open it.')
        ->toContain('● Keyring')->toContain('● Projects and spaces')->toContain('Password or recovery key:')
        ->toContain('Enter unlocks. Esc twice quits.')
        ->not->toContain('Overview')->not->toContain('Acme');
});

it('draws a viewer\'s lock screen by its protection', function (): void {
    $records = OwnRecords::make('own password');
    $this->cli->call('container.create', ['name' => 'Vault', 'kind' => 'space', 'protection' => 'own', 'encryption' => $records['encryption'], 'keypair' => $records['keypair']]);

    expect(Render::text(lockedViewer($this)[0]->build(), 120, 30))
        ->toContain('Project Acme is locked')->toContain('Enter the keyring password or the recovery key, or use your security key.')
        ->toContain('● Keyring')->toContain('● Notes');
    expect(Render::text(lockedViewer($this, 'space', 'vault')[0]->build(), 120, 30))
        ->toContain('Space Vault is locked')->toContain('Enter its password or recovery key, or use your security key.')
        ->toContain('● Password')->toContain('● Notes');
});

it('says what each stage of the dashboard found, for the password and the recovery key', function (): void {
    $viewer = lockedDashboard($this);
    Keys::type($viewer, 'keyring password');
    Keys::press($viewer, KeyCode::Enter);
    expect(stageResults($viewer))->toBe(['password accepted', '1 project, 1 space'])
        ->and($viewer->showsLockScreen())->toBeFalse();

    Keys::press($viewer, KeyCode::Esc);
    Keys::type($viewer, $this->recovery);
    Keys::press($viewer, KeyCode::Enter);
    expect(stageResults($viewer)[0])->toBe('recovery key accepted');
});

it('says how many notes a viewer opened, with the keyring or its own password', function (): void {
    [$viewer, $data] = lockedViewer($this);
    openScreen($viewer);
    $data->act('notes.create', ['title' => 'One', 'summary' => 'x', 'body' => 'y']);
    Keys::press($viewer, KeyCode::Esc);
    Keys::type($viewer, 'keyring password');
    Keys::press($viewer, KeyCode::Enter);
    expect(stageResults($viewer))->toBe(['unlocked, and wiped again', '1 note']);

    $records = OwnRecords::make('own password');
    $this->cli->call('container.create', ['name' => 'Vault', 'kind' => 'space', 'protection' => 'own', 'encryption' => $records['encryption'], 'keypair' => $records['keypair']]);
    [$vault] = lockedViewer($this, 'space', 'vault');
    openScreen($vault, 'keyring password');
    expect($vault->showsLockScreen())->toBeTrue()
        ->and(Render::text($vault->build()))->toContain('Wrong password or recovery key.');
    Keys::type($vault, $records['recovery_key']);
    Keys::press($vault, KeyCode::Enter);
    expect(stageResults($vault))->toBe(['unlocked, and wiped again', '0 notes']);
});

it('opens with a security key without a PIN, with Enter on an empty field and with Ctrl+K', function (string $which): void {
    addKey(pin: false);
    $viewer = screenOf($this, $which);
    expect(Render::text($viewer->build(), 140, 30))->toContain('Enter on an empty field (or Ctrl+K) uses your security key.');

    Keys::press($viewer, KeyCode::Enter);
    $viewer->tick();
    expect(Render::text($viewer->build()))->toContain('touch your security key now');
    runStages($viewer);
    expect($viewer->showsLockScreen())->toBeFalse();

    Keys::press($viewer, KeyCode::Esc);
    $viewer->handle(CharKeyEvent::new('k', KeyModifiers::CONTROL));
    runStages($viewer);
    expect($viewer->showsLockScreen())->toBeFalse()
        ->and($this->terminal)->toBe([], 'a touch alone needs no terminal')
        ->and(array_filter($this->key->pins))->toBe([]);
})->with(['dashboard', 'viewer']);

it('asks for the PIN of a security key on the lock screen, hands it over and forgets it', function (string $which): void {
    addKey(pin: true);
    $viewer = screenOf($this, $which);
    Keys::press($viewer, KeyCode::Enter);
    expect(Render::text($viewer->build(), 110, 30))->toContain('PIN of your security key:');

    openScreen($viewer, '9999');
    expect($viewer->showsLockScreen())->toBeTrue()
        ->and(Render::text($viewer->build(), 110, 30))->toContain('Wrong PIN for the hardware key.');

    Keys::press($viewer, KeyCode::Enter);
    openScreen($viewer, '1234');
    expect($viewer->showsLockScreen())->toBeFalse()
        ->and(end($this->key->pins))->toBe('1234')
        ->and(app(PinHandover::class)->pin())->toBeNull()
        ->and($this->terminal)->toBe([]);
})->with(['dashboard', 'viewer']);

it('has the PIN asked on the normal terminal when the key\'s tool cannot take it', function (string $which): void {
    addKey(pin: true);
    $this->key->supportsPin = false;
    $viewer = screenOf($this, $which);
    Keys::press($viewer, KeyCode::Enter);
    runStages($viewer);

    expect($viewer->showsLockScreen())->toBeFalse()
        ->and($this->terminal)->toBe(['Touch your security key when it blinks. Enter its PIN if asked.']);
})->with(['dashboard', 'viewer']);

it('asks for the password and the security key together, but not for the key with the recovery key', function (string $which): void {
    app(RequireKeyWithPassword::class)->execute(app(Keyring::class)->records(UnlockCredentials::typed('keyring password')), 'keyring password', 'Desk', true);
    $touches = $this->key->touches();
    $viewer = screenOf($this, $which);
    expect(Render::text($viewer->build(), 140, 30))->toContain('Your security key is asked for next.');

    openScreen($viewer, $this->recovery);
    expect($viewer->showsLockScreen())->toBeFalse()
        ->and($this->key->touches())->toBe($touches);

    Keys::press($viewer, KeyCode::Esc);
    Keys::type($viewer, 'keyring password');
    Keys::press($viewer, KeyCode::Enter);
    expect(Render::text($viewer->build(), 110, 30))->toContain('PIN of your security key:');
    Keys::type($viewer, '1234');
    Keys::press($viewer, KeyCode::Enter);
    $results = stageResults($viewer);
    expect($viewer->showsLockScreen())->toBeFalse()
        ->and($results[0])->toBe($which === 'dashboard' ? 'password and security key accepted' : 'unlocked, and wiped again');
})->with(['dashboard', 'viewer']);

it('says when no security key is plugged in', function (string $which): void {
    addKey(pin: false);
    $this->key->present = false;
    $viewer = screenOf($this, $which);
    openScreen($viewer, '');

    expect($viewer->showsLockScreen())->toBeTrue()
        ->and(Render::text($viewer->build(), 110, 30))->toContain('No security key found.');
})->with(['dashboard', 'viewer']);

it('holds nothing that was typed after an unlock or a failed one', function (string $which, string $typed): void {
    // Without the test itself in reach of the screen: it holds the texts typed here.
    $this->suspend = static fn (Closure $work, ?string $notice = null): mixed => $work();
    $viewer = screenOf($this, $which);
    openScreen($viewer, $typed);

    expect(print_r($viewer->lockScreen(), true))->not->toContain($typed);
})->with(['dashboard', 'viewer'])->with(['keyring password', 'some wrong password']);

it('shows the code only after the last stage, and ends it on every lock', function (): void {
    [$viewer, $data] = lockedViewer($this);
    $header = fn (): string => explode("\n", Render::text($viewer->build(), 120))[0];
    Keys::type($viewer, 'keyring password');
    Keys::press($viewer, KeyCode::Enter);
    while ($viewer->lockScreen()->isBusy()) {
        expect($header())->not->toContain('AI ');
        $viewer->tick();
    }
    $code = $data->unlocker->code;
    expect($header())->toContain("AI {$code}");

    idleFor($viewer, 1801);
    $viewer->tick();
    expect($data->unlocker->code)->toBeNull()
        ->and($this->svc->client('mcp')->client->error('session.use', ['code' => $code])['code'])->toBe('code_invalid');
});

it('says so when it was locked from outside between the stages', function (): void {
    [$viewer] = lockedViewer($this);
    Keys::type($viewer, 'keyring password');
    Keys::press($viewer, KeyCode::Enter);
    $viewer->tick();
    $viewer->tick();
    $this->cli->call('lock');
    runStages($viewer);

    expect($viewer->showsLockScreen())->toBeTrue()
        ->and(Render::text($viewer->build(), 110, 30))->toContain('It was locked again. Try once more.');
});

it('leaves nothing unlocked when the notes cannot be read', function (): void {
    [$viewer, $data] = lockedViewer($this);
    openScreen($viewer);
    $data->act('notes.create', ['title' => 'One', 'summary' => 'x', 'body' => 'y']);
    Keys::press($viewer, KeyCode::Esc);
    $items = glob($this->home.'/projects/acme/vault.*/*');
    expect($items)->not->toBe([]);
    foreach (array_filter($items, is_file(...)) as $item) {
        file_put_contents($item, 'damaged');
    }

    openScreen($viewer);
    expect($viewer->showsLockScreen())->toBeTrue()
        ->and(Render::text($viewer->build(), 110, 30))->toContain('The notes cannot be read:')
        ->and($data->lockedBy)->toBeNull('its own lock is not one from outside')
        ->and(array_column($viewer->lockScreen()->stages(), 'light'))->toBe([StageLight::Green, StageLight::Red])
        ->and($data->unlocker->code)->toBeNull()
        ->and(collect($this->cli->call('container.list')['containers'])->firstWhere('slug', 'acme')['locked'])->toBeTrue();
});

it('tries a wrong PIN on one security key only, for a key blocks after a few', function (string $which): void {
    addKey(pin: true);
    app(AddHardwareKey::class)->execute(app(Keyring::class)->records(UnlockCredentials::typed('keyring password')), 'Spare', true);
    $viewer = screenOf($this, $which);
    $this->key->pins = [];
    Keys::press($viewer, KeyCode::Enter);
    openScreen($viewer, '9999');

    expect($viewer->showsLockScreen())->toBeTrue()
        ->and(Render::text($viewer->build(), 110, 30))->toContain('Wrong PIN for the hardware key.')
        ->and($this->key->pins)->toBe(['9999']);
})->with(['dashboard', 'viewer']);

it('locks once per idle time when another viewer keeps the space open, and says that it stays open', function (string $kind, string $slug, string $says): void {
    $this->cli->call('container.create', ['name' => 'Open', 'kind' => 'project', 'protection' => 'none']);
    foreach (['acme', 'open'] as $project) {
        $this->cli->call('container.link', ['project' => $project, 'space' => 'team', 'mode' => 'read']);
    }
    [$project] = lockedViewer($this);
    openScreen($project);
    [$viewer, $data] = lockedViewer($this, $kind, $slug);
    expect($viewer->showsLockScreen())->toBeFalse();

    idleFor($viewer, 1801);
    $before = count($data->backend->caller->sent);
    for ($i = 0; $i < 20; $i++) {
        $viewer->tick();
    }
    $locks = array_filter(array_slice($data->backend->caller->sent, $before), fn (string $line): bool => str_contains($line, '"method":"lock"'));
    expect($locks)->toHaveCount(1)
        ->and($viewer->showsLockScreen())->toBeFalse()
        ->and($viewer->status()->text())->toContain($says)->not->toContain('were let go');
})->with([
    'the space itself' => ['space', 'team', 'Space Team stays open, because another viewer has it open too.'],
    'a project without a password' => ['project', 'open', 'Still open, because another viewer has it open too: Team.'],
]);

it('says so when the service does not lock an idle viewer, and asks again after a minute', function (): void {
    $backend = new FailingBackend(new InProcessBackend($this->svc->client('viewer')));
    $data = new ViewerData($backend, 'project', 'acme', notifier: new Notifier(fn (string $out) => null));
    $data->open();
    $viewer = ViewerScreen::viewer($data, $this->suspend);
    openScreen($viewer);
    $backend->fails = 'lock';
    idleFor($viewer, 1801);
    for ($i = 0; $i < 20; $i++) {
        $viewer->tick();
    }
    expect($backend->failed)->toBe(1)
        ->and($viewer->status()->text())->toContain('That failed, and it is still open: No lock today.')->not->toContain('another viewer');

    $backend->fails = null;
    $data->stayedOpenAt -= 61;
    $viewer->tick();
    expect($viewer->showsLockScreen())->toBeTrue();
});

it('keeps the dashboard locked when the projects and spaces cannot be read', function (): void {
    $backend = new FailingBackend(new InProcessBackend($this->svc->client('dashboard')));
    $viewer = DashboardScreen::viewer(new DashboardData($backend), new Launcher(new ProcessLaunchRunner, $this->home), $this->suspend);
    $backend->fails = 'container.list';
    openScreen($viewer);
    expect($viewer->showsLockScreen())->toBeTrue()
        ->and(Render::text($viewer->build(), 110, 30))->toContain('The projects and spaces cannot be read: No container.list today.');

    $backend->fails = null;
    openScreen($viewer);
    expect($viewer->showsLockScreen())->toBeFalse();
});

it('locks an idle viewer itself, says why, and wipes the key in the service', function (): void {
    [$viewer] = lockedViewer($this, idleLockSeconds: 1800);
    openScreen($viewer);
    idleFor($viewer, 1700);
    $viewer->tick();
    expect($viewer->showsLockScreen())->toBeFalse();

    idleFor($viewer, 1801);
    $viewer->tick();
    expect(Render::text($viewer->build(), 110, 30))->toContain('Locked after 30 minutes without activity.')
        ->and(collect($this->cli->call('container.list')['containers'])->firstWhere('slug', 'acme')['locked'])->toBeTrue();
});

it('counts an AI call as activity, also one that only reads', function (): void {
    [$viewer, $data] = lockedViewer($this);
    openScreen($viewer);
    $this->svc->now = time();
    $ai = $this->svc->client('mcp');
    $ai->call('session.use', ['code' => $data->unlocker->code]);
    $viewer->tick();
    $ai->call('notes.index');
    // A read sends no event: the viewer asks again every few seconds.
    (new ReflectionProperty(ViewerData::class, 'callsReadAt'))->setValue($data, 0.0);
    $viewer->tick();
    expect($data->calls[0]['tool'])->toBe('notes_index');

    idleFor($viewer, 1801);
    $viewer->tick();
    expect($viewer->showsLockScreen())->toBeFalse();
});

it('says why when the service locked it, until the next unlock', function (Closure $lock, string $reason): void {
    [$viewer] = lockedViewer($this);
    openScreen($viewer);
    $lock($this);
    $viewer->tick();
    $viewer->tick();

    $text = Render::text($viewer->build(), 110, 30);
    expect($text)->toContain($reason)->toContain('● Keyring')
        ->and(array_column($viewer->lockScreen()->stages(), 'light'))->toBe([StageLight::Red, StageLight::Red]);

    openScreen($viewer);
    Keys::press($viewer, KeyCode::Esc);
    expect(Render::text($viewer->build(), 110, 30))->toContain('Locked by you.')->not->toContain($reason);
})->with([
    'securenotes lock' => [fn (object $test) => $test->cli->call('lock', ['kind' => 'project', 'slug' => 'acme']), 'Locked from outside this viewer'],
    'its own idle lock' => [function (object $test): void {
        $test->svc->now += 100_000;
        $test->svc->state()->lockIdle($test->svc->service);
    }, 'The service locked it after 30 minutes without activity.'],
]);

it('opens a container without a password without the lock screen', function (): void {
    $this->cli->call('container.create', ['name' => 'Open', 'kind' => 'project', 'protection' => 'none']);
    [$viewer] = lockedViewer($this, 'project', 'open');
    expect($viewer->showsLockScreen())->toBeFalse();

    idleFor($viewer, 100_000);
    $viewer->tick();
    expect($viewer->showsLockScreen())->toBeFalse();
});
