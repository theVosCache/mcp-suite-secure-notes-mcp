<?php

declare(strict_types=1);

use App\SecureNotes\Client\KeyringEditor;
use App\SecureNotes\Client\ServiceCaller;
use App\SecureNotes\Client\Unlocker;
use App\SecureNotes\Containers\ContainerPaths;
use App\SecureNotes\Containers\ContainerStore;
use App\SecureNotes\Crypto\Unlock\UnlockCredentials;
use App\SecureNotes\Crypto\Vault\ItemId;
use App\SecureNotes\Data\ContainerConfig;
use App\SecureNotes\Server\SecureNotesService;
use Symfony\Component\Process\Process;
use Tests\Support\InProcess;
use Tests\Support\Processes as Tool;
use Tests\Support\RecordingCaller;

/** @return array<string, mixed> a container as container.list gives it to this client */
function listed(RecordingCaller $client, string $slug): array
{
    return collect($client->call('container.list')['containers'])->firstWhere('slug', $slug);
}

/** Gives every file of a container this date. */
function dateFiles(ContainerConfig $config, int $time): void
{
    $paths = app(ContainerPaths::class);
    touch($paths->config($config->slug, $config->kind), $time);
    foreach (glob($paths->vault($config->slug, $config->vaultGeneration, $config->kind).'/*') ?: [] as $file) {
        touch($file, $time);
    }
}

beforeEach(function (): void {
    $this->svc = new InProcess;
    $this->cli = $this->svc->client('cli');
    (new KeyringEditor($this->cli))->create('keyring password');
    $this->cli->call('container.create', ['name' => 'Acme', 'kind' => 'project', 'protection' => 'keyring']);
    $this->cli->call('container.create', ['name' => 'Plain', 'kind' => 'project', 'protection' => 'none']);
    $this->cli->call('container.create', ['name' => 'Team', 'kind' => 'space', 'protection' => 'keyring']);
    $this->cli->call('container.link', ['project' => 'acme', 'space' => 'team', 'mode' => 'write']);
    $this->viewer = $this->svc->client('viewer');
    $this->tui = new Unlocker($this->viewer);
    $this->tui->open('project', 'acme');
    $this->tui->unlock(UnlockCredentials::typed('keyring password'));
    $this->ai = $this->svc->client('mcp', 'claude-code');
});

it('gives the items and the last change of an unlocked, a locked and a plain container', function (): void {
    foreach (['One', 'Two'] as $title) {
        $this->viewer->call('notes.create', ['title' => $title, 'summary' => 'x', 'body' => 'y']);
    }
    $this->cli->call('notes.create', ['kind' => 'project', 'slug' => 'plain', 'title' => 'Open', 'summary' => 'x', 'body' => 'y']);
    $acme = app(ContainerStore::class)->find('acme');
    dateFiles($acme, 1_700_000_000);

    expect(listed($this->cli, 'acme'))->toMatchArray(['locked' => false, 'items' => 2, 'changed_at' => '2023-11-14T22:13:20Z'])
        ->and(listed($this->cli, 'plain')['items'])->toBe(1)
        ->and(listed($this->cli, 'team')['items'])->toBe(0)
        ->and(listed($this->cli, 'team')['changed_at'])->toMatch('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', 'an empty container has the date of its config');

    $this->tui->lock();
    expect(listed($this->cli, 'acme'))->toMatchArray(['locked' => true, 'items' => 2, 'changed_at' => '2023-11-14T22:13:20Z']);

    // The newest file counts, whether that is an item or the config.
    $vault = app(ContainerPaths::class)->vault('acme', $acme->vaultGeneration);
    touch((glob($vault.'/*') ?: [])[0], 1_700_000_060);
    expect(listed($this->cli, 'acme')['changed_at'])->toBe('2023-11-14T22:14:20Z');
    touch(app(ContainerPaths::class)->config('acme'), 1_700_000_120);
    expect(listed($this->cli, 'acme')['changed_at'])->toBe('2023-11-14T22:15:20Z');
});

it('reads names and dates only: a file that is no item does not count, and one that cannot be opened does', function (): void {
    $vault = app(ContainerPaths::class)->vault('acme', app(ContainerStore::class)->find('acme')->vaultGeneration);
    if (! is_dir($vault)) {
        mkdir($vault, 0700, true);
    }
    file_put_contents($vault.'/notes.tmp', 'x');
    $item = $vault.'/'.ItemId::generate();
    file_put_contents($item, 'this is not encrypted at all');
    chmod($item, 0000);
    $this->tui->lock();

    expect(listed($this->cli, 'acme'))->toMatchArray(['locked' => true, 'items' => 1]);
});

it('tells an AI nothing new about a container', function (): void {
    $this->ai->call('session.use', ['code' => $this->tui->code]);

    expect(listed($this->ai, 'acme'))->not->toHaveKeys(['items'])->not->toHaveKeys(['changed_at'])
        ->and(listed($this->viewer, 'acme'))->toHaveKeys(['items', 'changed_at']);
});

it('lists the AI calls on the viewer\'s container, the newest first, without what they were about', function (): void {
    expect($this->viewer->call('tui.calls'))->toBe(['calls' => []]);

    $this->ai->call('session.use', ['code' => $this->tui->code]);
    $binding = $this->viewer->call('tui.ai.list')['sessions'][0]['id'];
    $note = $this->ai->call('notes.create', ['title' => 'Secret title', 'summary' => 'Secret summary', 'body' => 'Secret body'])['note'];
    $this->svc->now += 60;
    $this->ai->client->error('notes.get', ['id' => 'nope']);
    $this->ai->call('project_info.get');
    // What the user does in the viewer is not an AI call.
    $this->viewer->call('notes.get', ['id' => $note['id']]);

    $calls = $this->viewer->call('tui.calls')['calls'];
    expect($calls[0])->toBe(['time' => '2027-01-15T08:01:00Z', 'tool' => 'project_info', 'binding' => $binding, 'outcome' => 'ok'])
        ->and($calls[1]['tool'])->toBe('notes_get')
        ->and($calls[1]['outcome'])->not->toBe('ok')
        ->and($calls[2])->toBe(['time' => '2027-01-15T08:00:00Z', 'tool' => 'notes_create', 'binding' => $binding, 'outcome' => 'ok'])
        ->and($calls)->toHaveCount(3)
        ->and(json_encode($calls))->not->toContain('Secret')->not->toContain('nope')->not->toContain($note['id'])->not->toContain((string) $this->tui->code);
});

it('shows a call on a linked space in the viewers of both, and no other call of the project in the space\'s', function (): void {
    $space = $this->svc->client('viewer');
    (new Unlocker($space))->open('space', 'team');
    $this->ai->call('session.use', ['code' => $this->tui->code]);
    $this->ai->call('notes.create', ['space' => 'team', 'title' => 'Plan', 'summary' => 'x', 'body' => 'y']);
    $this->ai->call('notes.index');

    expect(array_column($this->viewer->call('tui.calls')['calls'], 'tool'))->toBe(['notes_index', 'notes_create'])
        ->and(array_column($space->call('tui.calls')['calls'], 'tool'))->toBe(['notes_create']);
});

it('keeps the last 50 calls', function (): void {
    $this->ai->call('session.use', ['code' => $this->tui->code]);
    $this->ai->call('project_info.get');
    for ($i = 0; $i < 50; $i++) {
        $this->ai->call('notes.index');
    }

    expect($this->viewer->call('tui.calls')['calls'])->toHaveCount(50)
        ->and(array_unique(array_column($this->viewer->call('tui.calls')['calls'], 'tool')))->toBe(['notes_index']);
});

it('forgets the calls on every kind of lock', function (Closure $lock): void {
    $this->ai->call('session.use', ['code' => $this->tui->code]);
    $this->ai->call('notes.index');
    expect($this->viewer->call('tui.calls')['calls'])->toHaveCount(1);
    $lock($this);

    expect($this->viewer->call('tui.calls')['calls'])->toBe([]);
})->with([
    'the viewer locks' => [fn (object $test) => $test->tui->lock()],
    'the CLI locks it' => [fn (object $test) => $test->cli->call('lock', ['kind' => 'project', 'slug' => 'acme'])],
    'the CLI locks all' => [fn (object $test) => $test->cli->call('lock')],
    'the idle lock' => [function (object $test): void {
        $test->svc->now += 100_000;
        $test->svc->state()->lockIdle($test->svc->service);
    }],
]);

it('forgets the calls on a container without a password when its viewer locks or closes, or it is deleted', function (): void {
    $open = function (): array {
        $viewer = $this->svc->client('viewer');
        $tui = new Unlocker($viewer);
        $tui->open('project', 'plain');
        $ai = $this->svc->client('mcp');
        $ai->call('session.use', ['code' => $tui->code]);
        $ai->call('notes.index');
        expect($viewer->call('tui.calls')['calls'])->toHaveCount(1);

        return [$viewer, $tui];
    };

    [$viewer, $tui] = $open();
    $tui->lock();
    expect($viewer->call('tui.calls')['calls'])->toBe([]);
    $viewer->client->disconnect();

    [$viewer] = $open();
    $viewer->client->disconnect();
    expect($this->svc->state()->recent->of('project:plain'))->toBe([]);

    $this->svc->state()->recent->add('project:plain', 0, 'notes.get', null, 'ok');
    $this->cli->call('container.delete', ['kind' => 'project', 'slug' => 'plain', 'confirm' => 'Plain']);
    expect($this->svc->state()->recent->of('project:plain'))->toBe([]);
});

it('gives the calls to a viewer only, and only those of the container it opened', function (): void {
    foreach (['cli', 'dashboard', 'mcp'] as $kind) {
        expect($this->svc->client($kind)->client->error('tui.calls')['code'])->toBe('refused');
    }
    $other = $this->svc->client('viewer');
    expect($other->client->error('tui.calls')['code'])->toBe('refused');

    $this->ai->call('session.use', ['code' => $this->tui->code]);
    $this->ai->call('notes.index');
    $other->call('tui.open', ['kind' => 'project', 'slug' => 'plain']);
    expect($other->call('tui.calls', ['kind' => 'project', 'slug' => 'acme']))->toBe(['calls' => []]);
});

it('answers both through a real socket', function (): void {
    $this->svc->stop();
    Tool::serve($this->home);
    $client = Tool::client($this->home, 'viewer');
    $tui = new Unlocker(new ServiceCaller($client));
    $tui->open('project', 'acme');
    $tui->unlock(UnlockCredentials::typed('keyring password'));
    $ai = Tool::client($this->home, 'mcp');
    $ai->call('session.use', ['code' => $tui->code]);
    $ai->call('notes.create', ['title' => 'One', 'summary' => 'x', 'body' => 'y']);

    expect($client->call('tui.calls')['calls'][0])->toMatchArray(['tool' => 'notes_create', 'outcome' => 'ok'])
        ->and(collect($client->call('container.list')['containers'])->firstWhere('slug', 'acme'))->toMatchArray(['items' => 1])->toHaveKey('changed_at');
});

it('refuses a client of the version before with a plain answer', function (): void {
    $this->svc->stop();
    Tool::serve($this->home);
    [$answer] = Tool::raw($this->home, [['id' => 1, 'method' => 'hello', 'params' => ['api' => 2, 'client' => 'cli', 'name' => 'old']]]);

    expect(SecureNotesService::API)->toBe(3)
        ->and(json_encode($answer))->toContain('speaks API version 3, not 2');
});

it('says so when the running service is of the version before', function (): void {
    $this->svc->stop();
    @mkdir($this->home.'/run', 0700, true);
    // What a 0.3.0 service answers to a hello of this version.
    $old = new Process([PHP_BINARY, '-r', <<<'PHP'
        $server = stream_socket_server('unix://'.$argv[1]);
        while ($client = @stream_socket_accept($server, 20)) {
            while (($line = fgets($client)) !== false) {
                $id = json_decode($line, true)['id'] ?? null;
                fwrite($client, json_encode(['id' => $id, 'error' => ['code' => 'invalid', 'message' => 'The securenotes service speaks API version 2, not 3.']])."\n");
            }
        }
        PHP, Tool::socket($this->home)]);
    $old->start();
    Tool::waitFor(fn (): bool => file_exists(Tool::socket($this->home)), 5.0);

    $status = Tool::cli($this->home, ['project:create', 'New']);
    $old->stop(1);
    unlink(Tool::socket($this->home));

    expect($status->getExitCode())->not->toBe(0)
        ->and($status->getOutput().$status->getErrorOutput())->toContain('speaks API version 2, not 3');
});
