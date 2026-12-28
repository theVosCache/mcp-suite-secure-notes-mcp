<?php

declare(strict_types=1);

use App\SecureNotes\Client\KeyringEditor;
use App\SecureNotes\Client\OwnRecords;
use App\SecureNotes\Containers\ContainerPaths;
use App\SecureNotes\Containers\ContainerStore;
use App\SecureNotes\Crypto\CryptoService;
use App\SecureNotes\Crypto\Unlock\UnlockCredentials;
use App\SecureNotes\Data\ProjectTemplate;
use App\SecureNotes\Enums\ContainerKind;
use App\SecureNotes\Templates\TemplateStore;
use App\SecureNotes\Tui\Dashboard\DashboardData;
use App\SecureNotes\Tui\Dashboard\DashboardScreen;
use App\SecureNotes\Tui\Launch\Launcher;
use App\SecureNotes\Tui\Launch\LaunchRunner;
use PhpTui\Term\Event\CharKeyEvent;
use PhpTui\Term\KeyCode;
use PhpTui\Term\KeyModifiers;
use Tests\Support\InProcess;
use Tests\Support\InProcessBackend;
use TheVosCache\McpSuite\Service\Server\ServiceError;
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

    // Nothing is stored before the user has the recovery key: Enter alone does not go on.
    expect(Render::text($viewer->build(), 120))->toContain('Recovery key: write it down now');
    Keys::press($viewer, KeyCode::Enter);
    $viewer->tick();
    expect($data->keyring)->toBeNull()->and(Render::text($viewer->build(), 120))->toContain('These are not the last 8 characters');

    $key = typeRecoveryKey($viewer);
    $viewer->tick();
    expect($data->keyring)->not->toBeNull()->and(Render::text($viewer->build(), 120))->not->toContain($key);
    Keys::press($viewer, KeyCode::Esc);
    openScreen($viewer, $key);
    expect($viewer->showsLockScreen())->toBeFalse();
});

it('makes a project with its own password only after its recovery key is confirmed', function (): void {
    [$viewer, $data] = dashboard($this);
    $fill = function () use ($viewer): void {
        Keys::type($viewer, 'n');
        Keys::type($viewer, 'Vault');
        Keys::press($viewer, KeyCode::Tab);
        Keys::press($viewer, KeyCode::Right);
        Keys::press($viewer, KeyCode::Tab);
        Keys::type($viewer, 'own password');
        $viewer->handle(CharKeyEvent::new('s', KeyModifiers::CONTROL));
    };
    Keys::press($viewer, KeyCode::Tab);
    $fill();
    Keys::press($viewer, KeyCode::Esc);
    $data->reload();
    $viewer->tick();
    expect($data->containers)->toBe([]);

    $fill();
    typeRecoveryKey($viewer);
    $viewer->tick();
    expect($data->containers[0])->toMatchArray(['slug' => 'vault', 'protection' => 'own'])->and($viewer->activeTab()->isEditing())->toBeFalse();

    // A name that is taken is refused before a key is made.
    $fill();
    expect($data->message->text())->toBe("There already is a project 'Vault'.")->and(Render::text($viewer->build(), 120))->not->toContain('Recovery key: write');
});

it('refuses an empty name or an unknown template before it shows a recovery key', function (string $name, string $template, string $says): void {
    [$viewer, $data] = dashboard($this);
    Keys::press($viewer, KeyCode::Tab);
    Keys::type($viewer, 'n');
    Keys::type($viewer, $name);
    Keys::press($viewer, KeyCode::Tab);
    Keys::press($viewer, KeyCode::Right);
    Keys::press($viewer, KeyCode::Tab);
    Keys::type($viewer, 'own password');
    Keys::press($viewer, KeyCode::Tab);
    Keys::type($viewer, $template);
    $viewer->handle(CharKeyEvent::new('s', KeyModifiers::CONTROL));

    expect($data->message->text())->toBe($says)->and(Render::text($viewer->build(), 120))->not->toContain('Recovery key: write')
        ->and($this->cli->call('container.list')['containers'])->toBe([]);
})->with([
    ['', '', 'The name must contain letters or numbers.'],
    ['!!', '', 'The name must contain letters or numbers.'],
    [str_repeat('a', 121), '', 'The name must not exceed 120 characters.'],
    ['Vault', 'typo', "There is no template 'typo'."],
]);

it('makes nothing for an unknown template, and answers a create or keyring that is sent again', function (): void {
    expect(fn () => $this->cli->call('container.create', ['name' => 'Acme', 'kind' => 'project', 'protection' => 'none', 'template' => 'typo']))->toThrow(ServiceError::class, "There is no template 'typo'.")
        ->and($this->cli->call('container.list')['containers'])->toBe([]);

    $create = function (string $password): array {
        $records = OwnRecords::make($password);

        return ['name' => 'Vault', 'kind' => 'project', 'protection' => 'own', 'encryption' => $records['encryption'], 'keypair' => $records['keypair']];
    };
    $first = $create('own password');
    $made = $this->cli->call('container.create', $first);
    expect($this->cli->call('container.create', $first)['container'])->toBe($made['container'])
        ->and(fn () => $this->cli->call('container.create', $create('own password')))->toThrow(ServiceError::class, 'already exists')
        ->and($this->cli->call('container.list')['containers'])->toHaveCount(1);

    // Sent again after the service stopped halfway: the template and its links still come.
    $this->cli->call('container.create', ['name' => 'Team', 'kind' => 'space', 'protection' => 'none']);
    $template = app(TemplateStore::class)->create('Shop');
    app(TemplateStore::class)->save(new ProjectTemplate($template->slug, $template->name, $template->description, links: ['team', 'gone']));
    for ($i = 0; $i < 2; $i++) {
        expect($this->cli->call('container.create', [...$first, 'template' => $template->slug]))->toMatchArray(['linked' => ['Team'], 'missing' => ['gone']])
            ->and(app(ContainerStore::class)->find('vault')->template())->toBe($template->slug);
    }

    (new KeyringEditor($this->cli))->create('keyring password');
    (new KeyringEditor($this->cli))->changePassword(UnlockCredentials::typed('keyring password'), 'a new password');
    $sent = array_values(array_filter($this->cli->sent, fn (string $line): bool => str_contains($line, 'keyring.replace')));
    $again = fn (string $line): array => $this->cli->call('keyring.replace', json_decode($line, true)['params']);
    expect($again($sent[1])['hash'])->toBe($this->cli->call('keyring.get')['hash'])
        ->and(fn () => $again($sent[0]))->toThrow(ServiceError::class, 'changed since it was read');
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
    // It is about the selected project (docs), and the only space is filled in.
    Keys::type($viewer, 'l');
    expect(Render::text($viewer->build(), 120))->toContain('Link a space to Docs (docs)')->toContain('Every space: team.');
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

it('keeps the summary and whole rows on the Overview of a small terminal', function (): void {
    $this->cli->call('container.create', ['name' => 'A project with quite a long name', 'kind' => 'project', 'protection' => 'none']);
    $this->cli->call('container.create', ['name' => 'Team', 'kind' => 'space', 'protection' => 'none']);
    changedAt('a-project-with-quite-a-long-name', ContainerKind::Project, '-11 months');
    [$viewer] = dashboard($this);
    $text = Render::text($viewer->build(), 80, 24);

    expect($text)->toContain('Keyring: none yet.')->toContain('Open in a viewer now: 0')->toContain('Access: no requests waiting, 0 tokens active.')
        ->toMatch('/> +A project with quite ?… 0 items/')->toMatch('/Team +0 items/')
        ->toMatch('/A project.*… +Project +no password +0 items +changed 11 months ago/');
});

it('notices a viewer that opens or closes, which sends no event', function (): void {
    $this->cli->call('container.create', ['name' => 'Acme', 'kind' => 'project', 'protection' => 'none']);
    [$viewer, $data] = dashboard($this);
    $later = function () use ($viewer, $data): string {
        $loadedAt = new ReflectionProperty(DashboardData::class, 'loadedAt');
        $loadedAt->setValue($data, $loadedAt->getValue($data) - 2.0);
        $viewer->tick();

        return Render::text($viewer->build(), 120, 34);
    };
    expect($later())->toContain('Open in a viewer now: 0')->not->toContain('● Acme');

    $other = $this->svc->client('viewer');
    $other->call('tui.open', ['kind' => 'project', 'slug' => 'acme']);
    expect($later())->toContain('Open in a viewer now: 1')->toContain('● Acme');

    $other->client->disconnect();
    expect($later())->toContain('Open in a viewer now: 0')->not->toContain('● Acme');
});

it('links the selected one, also when its slug is a number, from both tabs', function (int $tabs, string $other, array $link): void {
    foreach ([['2024', 'project'], ['2025', 'project'], ['7', 'space'], ['8', 'space']] as [$name, $kind]) {
        $this->cli->call('container.create', ['name' => $name, 'kind' => $kind, 'protection' => 'none']);
    }
    [$viewer, $data] = dashboard($this);
    Keys::press($viewer, KeyCode::Tab, $tabs);
    Keys::press($viewer, KeyCode::Down);
    Keys::type($viewer, 'l');
    Keys::type($viewer, $other);
    $viewer->handle(CharKeyEvent::new('s', KeyModifiers::CONTROL));
    $viewer->tick();

    expect(collect($data->spaces())->mapWithKeys(fn (array $space): array => ["s{$space['slug']}" => array_column($space['links'], 'project')])->all())->toBe($link);
})->with([
    'projects' => [1, '7', ['s7' => ['2025'], 's8' => []]],
    'spaces' => [2, '2024', ['s7' => [], 's8' => ['2024']]],
]);

it('asks before it denies a request, and denies the one it asked about', function (): void {
    (new KeyringEditor($this->cli))->create('keyring password');
    foreach (['One', 'Two'] as $name) {
        $this->cli->call('container.create', ['name' => $name, 'kind' => 'project', 'protection' => 'keyring']);
    }
    $ask = function (string $project): object {
        $ai = $this->svc->client('mcp', 'claude-code');
        $ai->call('access.request', ['project' => $project, 'duration' => '1h', 'reason' => 'x', 'public_key' => base64_encode((new CryptoService)->generateKeypair()['public'])]);

        return $ai;
    };
    $first = $ask('one');
    $ask('two');
    [$viewer, $data] = dashboard($this);
    openScreen($viewer);
    Keys::press($viewer, KeyCode::Tab, 3);
    Keys::type($viewer, 'd');
    expect(Render::text($viewer->build(), 120))->toContain('the access to one?');

    // The first one goes while the question is open: the second is not denied in its place.
    $first->client->disconnect();
    $data->reload();
    $viewer->tick();
    Keys::press($viewer, KeyCode::Right);
    Keys::press($viewer, KeyCode::Enter);
    $viewer->tick();
    expect(array_column($data->access['requests'], 'project'))->toBe(['two']);

    Keys::type($viewer, 'd');
    Keys::press($viewer, KeyCode::Right);
    Keys::press($viewer, KeyCode::Enter);
    $viewer->tick();
    expect($data->access['requests'])->toBe([]);
});

it('switches and removes the link that is named, out of many', function (): void {
    $this->cli->call('container.create', ['name' => 'Acme', 'kind' => 'project', 'protection' => 'none']);
    foreach (range(1, 12) as $number) {
        $this->cli->call('container.create', ['name' => (string) $number, 'kind' => 'space', 'protection' => 'none']);
        $this->cli->call('container.link', ['project' => 'acme', 'space' => (string) $number]);
    }
    [$viewer, $data] = dashboard($this);
    $linked = fn (): array => array_column(collect($data->projects())->first()['linked'], 'mode', 'space');
    $send = function (string $key, string $slug) use ($viewer): void {
        Keys::type($viewer, $key);
        expect(Render::text($viewer->build(), 80, 24))->toContain('a link of Acme (acme)')->toContain('12 (');
        Keys::type($viewer, $slug);
        $viewer->handle(CharKeyEvent::new('s', KeyModifiers::CONTROL));
        $viewer->tick();
    };
    Keys::press($viewer, KeyCode::Tab);

    $send('w', '7');
    expect(array_keys($linked(), 'write', true))->toBe([7]);
    $send('w', '7');
    expect(array_keys($linked(), 'write', true))->toBe([]);
    $send('u', '11');
    expect($linked())->toHaveCount(11)->not->toHaveKey('11');
    $send('u', '99');
    expect($linked())->toHaveCount(11)->and($viewer->activeTab()->isEditing())->toBeTrue('an unknown slug keeps the form');
});

it('locks an open dashboard also while its keyring is damaged', function (): void {
    (new KeyringEditor($this->cli))->create('keyring password');
    [$viewer, $data] = dashboard($this);
    openScreen($viewer);
    file_put_contents(app(ContainerPaths::class)->keyring(), '{ broken');
    $data->reload();
    $viewer->tick();
    expect($viewer->showsLockScreen())->toBeFalse();
    Keys::press($viewer, KeyCode::Esc);
    expect($viewer->showsLockScreen())->toBeTrue();
});

it('stays locked when keyring.json gets damaged, and opens again when it is back', function (): void {
    (new KeyringEditor($this->cli))->create('keyring password');
    $path = app(ContainerPaths::class)->keyring();
    $good = (string) file_get_contents($path);
    [$viewer, $data] = dashboard($this);
    file_put_contents($path, '{"version":1}');
    $data->reload();
    $viewer->tick();
    expect($viewer->showsLockScreen())->toBeTrue();
    openScreen($viewer);
    expect($viewer->showsLockScreen())->toBeTrue()
        ->and(Render::text($viewer->build(), 120))->toContain('keyring.json cannot be read.');

    file_put_contents($path, $good);
    $data->reload();
    $viewer->tick();
    openScreen($viewer);
    expect($viewer->showsLockScreen())->toBeFalse();
});

it('says that a damaged keyring cannot be read, and does not offer to make one', function (string $contents): void {
    file_put_contents(app(ContainerPaths::class)->keyring(), $contents);
    [$viewer] = dashboard($this);
    expect(Render::text($viewer->build(), 120, 34))->toContain('Keyring: keyring.json cannot be read.')->not->toContain('none yet. Create it');

    Keys::press($viewer, KeyCode::BackTab);
    Keys::type($viewer, 'c');
    expect(Render::text($viewer->build(), 120, 34))->toContain('Put back a copy of the file from a backup.')->not->toContain('Make the keyring');
})->with(['{ broken', '[]', '{"version":1}']);

it('keeps the selected project when it moves in Recent activity', function (): void {
    foreach (['Alpha' => '-1 hour', 'Beta' => '-2 hours'] as $name => $when) {
        $this->cli->call('container.create', ['name' => $name, 'kind' => 'project', 'protection' => 'none']);
        changedAt(strtolower($name), ContainerKind::Project, $when);
    }
    [$viewer, $data] = dashboard($this);
    Keys::press($viewer, KeyCode::Left);
    Keys::press($viewer, KeyCode::Down);
    changedAt('beta', ContainerKind::Project, 'now');
    $data->reload();
    $viewer->tick();
    expect($data->recent()[0]['slug'])->toBe('beta');
    Keys::press($viewer, KeyCode::Enter);

    expect((string) end($this->runner->ran)[4])->toContain("'project' 'beta'");
});

it('says what is missing when there is nothing to link', function (): void {
    $this->cli->call('container.create', ['name' => 'Acme', 'kind' => 'project', 'protection' => 'none']);
    [$viewer] = dashboard($this);
    Keys::press($viewer, KeyCode::Tab);
    Keys::type($viewer, 'l');

    expect($viewer->status()->text())->toBe('A link needs a project and a space: make the space first.');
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
        ->toContain('Press n in the Projects tab to make one.')->toContain('Press n in the Spaces tab to make one.')
        ->toContain('Recent activity')->toContain('Nothing yet.');
    // The whole status line fits on a normal terminal.
    expect(Render::text($viewer->build(), 80, 24))->toContain('o or Enter opens it. Tab next tab.');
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
