<?php

declare(strict_types=1);

use App\SecureNotes\Client\KeyringEditor;
use App\SecureNotes\Containers\ContainerPaths;
use App\SecureNotes\Containers\ContainerStore;
use App\SecureNotes\Crypto\CryptoService;
use App\SecureNotes\Enums\ContainerKind;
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

    Keys::press($viewer, KeyCode::Tab, 5);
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
    openScreen($viewer, 'wrong password');
    expect($viewer->showsLockScreen())->toBeTrue()
        ->and(Render::text($viewer->build()))->toContain('Wrong password or recovery key.');

    openScreen($viewer);
    expect($viewer->showsLockScreen())->toBeFalse()
        ->and(Render::text($viewer->build(), 110))->toContain('securenotes dashboard')->toContain('Acme')->toContain('1 keyring')
        ->and(collect($this->cli->call('container.list')['containers'])->firstWhere('slug', 'acme')['locked'])->toBeTrue();
});

it('makes a project and links a space, through forms', function (): void {
    [$viewer, $data] = dashboard($this);
    $submit = fn () => $viewer->handle(CharKeyEvent::new('s', KeyModifiers::CONTROL));

    Keys::press($viewer, KeyCode::Tab);
    Keys::type($viewer, 'n');
    Keys::type($viewer, 'Docs');
    Keys::press($viewer, KeyCode::Tab);
    Keys::press($viewer, KeyCode::Right, 2);
    $submit();
    $viewer->tick();
    expect(Render::text($viewer->build(), 120))->toContain('Docs (docs)');
    Keys::press($viewer, KeyCode::Tab);
    Keys::type($viewer, 'n');
    Keys::type($viewer, 'Team');
    Keys::press($viewer, KeyCode::Tab);
    Keys::press($viewer, KeyCode::Right, 2);
    $submit();
    $viewer->tick();

    expect(collect($data->containers)->pluck('slug')->all())->toContain('docs', 'team');

    Keys::press($viewer, KeyCode::BackTab);
    // The selected project (docs) fills the project field.
    Keys::type($viewer, 'l');
    Keys::press($viewer, KeyCode::Tab);
    Keys::type($viewer, 'team');
    $submit();
    $viewer->tick();

    expect(collect($data->containers)->firstWhere('slug', 'team')['links'])->toBe([['project' => 'docs', 'mode' => 'read']])
        ->and(Render::text($viewer->build(), 120))->toContain('Spaces: Team (read)');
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
        ->and(Render::text($viewer->build(), 120))->toContain('already open in a viewer');
});

it('renders its tabs at 80 columns', function (): void {
    $this->cli->call('container.create', ['name' => 'Acme', 'kind' => 'project', 'protection' => 'none']);
    [$viewer] = dashboard($this);

    foreach (range(1, 6) as $tab) {
        expect(Render::text($viewer->build(), 80, 30))->not->toBe('');
        Keys::press($viewer, KeyCode::Tab);
    }
});

/** Gives a container's files a date, so the last change is known. */
function changedAt(string $slug, ContainerKind $kind, string $when): void
{
    $config = app(ContainerStore::class)->find($slug, $kind);
    $paths = app(ContainerPaths::class);
    foreach ([$paths->config($slug, $kind), ...glob($paths->vault($slug, $config->vaultGeneration, $kind).'/*') ?: []] as $file) {
        touch($file, (int) strtotime($when));
    }
}

it('shows an empty home on the Overview, and how to start', function (): void {
    [$viewer] = dashboard($this);
    $text = Render::text($viewer->build(), 160, 34);

    expect($text)->toContain('Overview')->toContain('Projects')->toContain('Spaces')->toContain('Access')->toContain('Templates')->toContain('Security')
        ->toContain('Keyring: none yet. Create it in the Security tab.')
        ->toContain('Projects: 0')->toContain('Spaces: 0')->toContain('Open in a viewer now: 0')
        ->toContain('Access: no requests waiting, 0 tokens active.')
        ->toContain('securenotes project:create <name>')->toContain('Recent activity')->toContain('Nothing yet.');
});

it('shows the keyring, the projects and spaces and what changed last on the Overview', function (): void {
    $this->svc->now = time();
    (new KeyringEditor($this->cli))->create('keyring password');
    foreach ([['Acme', 'project', 'keyring'], ['Open', 'project', 'none'], ['Team', 'space', 'none']] as [$name, $kind, $protection]) {
        $this->cli->call('container.create', ['name' => $name, 'kind' => $kind, 'protection' => $protection]);
    }
    foreach (['One', 'Two'] as $title) {
        $this->cli->call('notes.create', ['kind' => 'space', 'slug' => 'team', 'title' => $title, 'summary' => 'x', 'body' => 'y']);
    }
    changedAt('acme', ContainerKind::Project, '-5 days');
    changedAt('open', ContainerKind::Project, '-3 hours');
    changedAt('team', ContainerKind::Space, '-1 hour');
    $this->svc->client('viewer')->call('tui.open', ['kind' => 'project', 'slug' => 'open']);
    $this->svc->client('mcp', 'claude-code')->call('access.request', ['project' => 'acme', 'duration' => '1h', 'reason' => 'x', 'public_key' => base64_encode((new CryptoService)->generateKeypair()['public'])]);
    [$viewer] = dashboard($this);
    openScreen($viewer);

    $lines = explode("\n", Render::text($viewer->build(), 120, 34));
    $text = implode("\n", $lines);
    expect($text)->toContain('Keyring: password, 0 security keys. Created '.gmdate('Y-m-d').'.')
        ->toContain('Projects: 2 (1 keyring, 1 no password)')->toContain('Spaces: 1 (1 no password)')
        ->toContain('Open in a viewer now: 1')->toContain('Access: 1 request waits for you (Access tab), 0 tokens active.')
        ->toContain('Projects (● open in a viewer) *')->toMatch('/● Open +no password +0 items/')->toMatch('/Team +no password +2 items/');

    $recent = array_slice($lines, (int) array_key_last(array_filter($lines, fn (string $line): bool => str_contains($line, 'Recent activity'))) + 1, 3);
    expect($recent[0])->toMatch('/Team +Space +no password +2 items +changed 1 hour ago/')
        ->and($recent[1])->toMatch('/● Open +Project +no password +0 items +changed 3 hours ago/')
        ->and($recent[2])->toMatch('/Acme +Project +keyring +0 items +changed 5 days ago/');
});

it('opens a viewer from each list of the Overview, with Left, Right, Up, Down, o and Enter', function (): void {
    foreach ([['Alpha', 'project'], ['Beta', 'project'], ['Team', 'space']] as [$name, $kind]) {
        $this->cli->call('container.create', ['name' => $name, 'kind' => $kind, 'protection' => 'none']);
    }
    changedAt('alpha', ContainerKind::Project, '-1 hour');
    changedAt('beta', ContainerKind::Project, '-2 hours');
    changedAt('team', ContainerKind::Space, '-3 hours');
    [$viewer] = dashboard($this);
    $opened = fn (): string => (string) end($this->runner->ran)[4];

    Keys::press($viewer, KeyCode::Down);
    Keys::type($viewer, 'o');
    expect($opened())->toContain("'project' 'beta'");

    Keys::press($viewer, KeyCode::Right);
    expect(Render::text($viewer->build(), 120))->toContain('Spaces *')->not->toContain('viewer) *');
    Keys::press($viewer, KeyCode::Enter);
    expect($opened())->toContain("'space' 'team'");

    Keys::press($viewer, KeyCode::Right);
    expect(Render::text($viewer->build(), 120))->toContain('Recent activity *');
    Keys::press($viewer, KeyCode::End);
    Keys::press($viewer, KeyCode::Up);
    Keys::press($viewer, KeyCode::Enter);
    expect($opened())->toContain("'project' 'beta'");

    Keys::press($viewer, KeyCode::Left, 2);
    Keys::press($viewer, KeyCode::Home);
    Keys::press($viewer, KeyCode::Enter);
    expect($opened())->toContain("'project' 'alpha'")->and($this->runner->ran)->toHaveCount(4);
});

it('does nothing on Enter in an empty list', function (): void {
    [$viewer] = dashboard($this);
    foreach (range(1, 3) as $list) {
        Keys::press($viewer, KeyCode::Enter);
        Keys::press($viewer, KeyCode::Right);
    }

    expect($this->runner->ran)->toBe([]);
});

it('renames, unlinks, switches a link and deletes from the Projects and the Spaces tab', function (string $kind, int $tabs): void {
    $this->cli->call('container.create', ['name' => 'Acme', 'kind' => 'project', 'protection' => 'none']);
    $this->cli->call('container.create', ['name' => 'Team', 'kind' => 'space', 'protection' => 'none']);
    $this->cli->call('container.link', ['project' => 'acme', 'space' => 'team']);
    [$viewer, $data] = dashboard($this);
    $links = fn (): array => collect($data->containers)->firstWhere('slug', 'team')['links'] ?? [];
    $submit = function () use ($viewer): void {
        $viewer->handle(CharKeyEvent::new('s', KeyModifiers::CONTROL));
        $viewer->tick();
    };
    Keys::press($viewer, KeyCode::Tab, $tabs);

    Keys::type($viewer, 'w');
    $submit();
    expect($links())->toBe([['project' => 'acme', 'mode' => 'write']]);

    Keys::type($viewer, 'u');
    $submit();
    expect($links())->toBe([]);

    Keys::type($viewer, 'r');
    Keys::type($viewer, ' two');
    $submit();
    $slug = $kind === 'project' ? 'acme' : 'team';
    $name = collect($data->containers)->firstWhere('slug', $slug)['name'];
    expect($name)->toEndWith(' two')->and(Render::text($viewer->build(), 120))->toContain("{$name} ({$slug})");

    Keys::type($viewer, 'd');
    Keys::press($viewer, KeyCode::Right);
    Keys::press($viewer, KeyCode::Enter);
    Keys::type($viewer, $name);
    $submit();
    expect(array_column($data->containers, 'kind'))->toBe([$kind === 'project' ? 'space' : 'project']);

    Keys::type($viewer, 'o');
    expect($this->runner->ran)->toBe([]);
})->with(['projects' => ['project', 1], 'spaces' => ['space', 2]]);

it('keeps the selected row of a long list in sight', function (): void {
    foreach (range(1, 30) as $number) {
        $this->cli->call('container.create', ['name' => sprintf('Project %02d', $number), 'kind' => 'project', 'protection' => 'none']);
    }
    [$viewer] = dashboard($this);
    expect(Render::text($viewer->build(), 110, 30))->not->toContain('> ● Project 30')->not->toContain('Project 30  ');
    Keys::press($viewer, KeyCode::End);
    expect(Render::text($viewer->build(), 110, 30))->toContain('>   Project 30');

    Keys::press($viewer, KeyCode::Tab);
    Keys::press($viewer, KeyCode::End);
    expect(Render::text($viewer->build(), 110, 30))->toContain('>   Project 30');
});
