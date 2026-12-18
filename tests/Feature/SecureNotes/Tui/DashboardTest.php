<?php

declare(strict_types=1);

use App\SecureNotes\Client\KeyringEditor;
use App\SecureNotes\Tui\Dashboard\DashboardData;
use App\SecureNotes\Tui\Dashboard\DashboardScreen;
use App\SecureNotes\Tui\Launch\Launcher;
use App\SecureNotes\Tui\Launch\LaunchRunner;
use PhpTui\Term\Event\CharKeyEvent;
use PhpTui\Term\KeyCode;
use PhpTui\Term\KeyModifiers;
use Tests\Support\InProcess;
use Tests\Support\InProcessBackend;
use TheVosCache\McpSuite\Tui\Testing\Keys;
use TheVosCache\McpSuite\Tui\Testing\Render;

final class FakeLaunchRunner implements LaunchRunner
{
    /** @var list<list<string>> */
    public array $ran = [];

    public function run(array $command): array
    {
        $this->ran[] = $command;

        return ['exit' => 0, 'error' => ''];
    }

    public function runInTerminal(array $command): int
    {
        $this->ran[] = $command;

        return 0;
    }
}

beforeEach(function (): void {
    $this->svc = new InProcess;
    $this->cli = $this->svc->client('cli');
    $this->runner = new FakeLaunchRunner;
});

function dashboard(object $test, string $where = 'tmux'): array
{
    $data = new DashboardData(new InProcessBackend($test->svc->client('dashboard')));
    $launcher = new Launcher($test->runner, $test->home, fn (string $name): string|false => $name === 'SECURENOTES_OPEN_IN' ? $where : false);
    $viewer = DashboardScreen::viewer($data, $launcher, fn (Closure $work, ?string $notice = null): mixed => $work());

    return [$viewer, $data];
}

it('makes the keyring from the Security tab when there is none, with no lock before that', function (): void {
    [$viewer, $data] = dashboard($this);
    expect($viewer->showsLockScreen())->toBeFalse();

    Keys::press($viewer, KeyCode::Tab, 3);
    Keys::type($viewer, 'c');
    Keys::type($viewer, 'keyring password');
    Keys::press($viewer, KeyCode::Tab);
    Keys::type($viewer, 'keyring password');
    Keys::press($viewer, KeyCode::Enter);
    $viewer->tick();

    expect($data->keyring)->not->toBeNull()
        ->and(Render::text($viewer->build(), 120))->toContain('Recovery key');
});

it('starts locked with a keyring, opens with its password, and holds nothing', function (): void {
    (new KeyringEditor($this->cli))->create('keyring password');
    $this->cli->call('container.create', ['name' => 'Acme', 'kind' => 'project', 'protection' => 'keyring']);
    [$viewer] = dashboard($this);

    expect($viewer->showsLockScreen())->toBeTrue();
    Keys::type($viewer, 'wrong password');
    Keys::press($viewer, KeyCode::Enter);
    expect($viewer->showsLockScreen())->toBeTrue()
        ->and(Render::text($viewer->build()))->toContain('did not open');

    Keys::type($viewer, 'keyring password');
    Keys::press($viewer, KeyCode::Enter);
    $viewer->tick();
    expect($viewer->showsLockScreen())->toBeFalse()
        ->and(Render::text($viewer->build(), 110))->toContain('acme')->toContain('locked')
        ->and(collect($this->cli->call('container.list')['containers'])->firstWhere('slug', 'acme')['locked'])->toBeTrue();
});

it('makes a project and links a space, through forms', function (): void {
    [$viewer, $data] = dashboard($this);
    $submit = fn () => $viewer->handle(CharKeyEvent::new('s', KeyModifiers::CONTROL));

    Keys::type($viewer, 'n');
    Keys::press($viewer, KeyCode::Tab);
    Keys::type($viewer, 'Docs');
    Keys::press($viewer, KeyCode::Tab);
    Keys::press($viewer, KeyCode::Right, 2);
    $submit();
    $viewer->tick();
    Keys::type($viewer, 'n');
    Keys::press($viewer, KeyCode::Right);
    Keys::press($viewer, KeyCode::Tab);
    Keys::type($viewer, 'Team');
    Keys::press($viewer, KeyCode::Tab);
    Keys::press($viewer, KeyCode::Right, 2);
    $submit();
    $viewer->tick();

    expect(collect($data->containers)->pluck('slug')->all())->toContain('docs', 'team');

    // The selected project (docs) fills the project field.
    Keys::type($viewer, 'l');
    Keys::press($viewer, KeyCode::Tab);
    Keys::type($viewer, 'team');
    $submit();
    $viewer->tick();

    expect(collect($data->containers)->firstWhere('slug', 'team')['links'])->toBe([['project' => 'docs', 'mode' => 'read']]);
});

it('opens a container TUI in a new tmux window, and refuses one that is already open', function (): void {
    $this->cli->call('container.create', ['name' => 'Acme', 'kind' => 'project', 'protection' => 'none']);
    [$viewer] = dashboard($this);

    Keys::press($viewer, KeyCode::Enter);
    expect($this->runner->ran[0][0])->toBe('tmux')
        ->and($this->runner->ran[0][4])->toContain('SECURENOTES_HOME='.$this->home)->toContain("'project' 'acme'")
        ->and(Render::text($viewer->build(), 120))->toContain('Opened Acme in a new tmux window');

    $this->svc->client('viewer')->call('tui.open', ['kind' => 'project', 'slug' => 'acme']);
    $viewer->tick();
    Keys::press($viewer, KeyCode::Enter);
    expect($this->runner->ran)->toHaveCount(1)
        ->and(Render::text($viewer->build(), 120))->toContain('already open in a TUI');
});

it('renders its tabs at 80 columns', function (): void {
    $this->cli->call('container.create', ['name' => 'Acme', 'kind' => 'project', 'protection' => 'none']);
    [$viewer] = dashboard($this);

    foreach (range(1, 4) as $tab) {
        expect(Render::text($viewer->build(), 80, 30))->not->toBe('');
        Keys::press($viewer, KeyCode::Tab);
    }
});
