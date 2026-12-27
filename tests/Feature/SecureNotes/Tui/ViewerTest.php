<?php

declare(strict_types=1);

use App\SecureNotes\Client\KeyringEditor;
use App\SecureNotes\Client\OwnRecords;
use App\SecureNotes\Crypto\Unlock\UnlockCredentials;
use App\SecureNotes\Tui\Viewer\InfoTab;
use App\SecureNotes\Tui\Viewer\ViewerData;
use App\SecureNotes\Tui\Viewer\ViewerScreen;
use PhpTui\Term\Event\CharKeyEvent;
use PhpTui\Term\KeyCode;
use PhpTui\Term\KeyModifiers;
use Tests\Support\InProcess;
use Tests\Support\InProcessBackend;
use TheVosCache\McpSuite\Service\Server\ServiceError;
use TheVosCache\McpSuite\Tui\Notifier;
use TheVosCache\McpSuite\Tui\TabbedViewer;
use TheVosCache\McpSuite\Tui\Testing\Keys;
use TheVosCache\McpSuite\Tui\Testing\Render;

beforeEach(function (): void {
    $this->svc = new InProcess;
    $this->cli = $this->svc->client('cli');
    (new KeyringEditor($this->cli))->create('keyring password');
    $this->cli->call('container.create', ['name' => 'Acme', 'kind' => 'project', 'protection' => 'keyring']);
    $this->cli->call('container.create', ['name' => 'Beta', 'kind' => 'project', 'protection' => 'keyring']);
    $this->cli->call('container.create', ['name' => 'Team', 'kind' => 'space', 'protection' => 'keyring']);
    $this->cli->call('container.link', ['project' => 'acme', 'space' => 'team', 'mode' => 'write']);
    $this->cli->call('container.link', ['project' => 'beta', 'space' => 'team', 'mode' => 'write']);
    $this->bells = [];
});

function viewerOf(object $test, string $kind, string $slug): array
{
    $backend = new InProcessBackend($test->svc->client('viewer'));
    $data = new ViewerData($backend, $kind, $slug, notifier: new Notifier(function (string $out) use ($test): void {
        $test->bells[] = $out;
    }));
    $data->open();

    return [ViewerScreen::viewer($data, fn (Closure $work, ?string $notice = null): mixed => $work()), $data, $backend];
}

function unlockScreen(TabbedViewer $viewer, string $password = 'keyring password'): void
{
    openScreen($viewer, $password);
}

function containerLocked(object $test, string $slug): bool
{
    return collect($test->cli->call('container.list')['containers'])->firstWhere('slug', $slug)['locked'];
}

it('opens on its lock screen, unlocks through the handover, and keeps no secret in the TUI', function (): void {
    [$viewer, $data, $backend] = viewerOf($this, 'project', 'acme');

    expect($viewer->showsLockScreen())->toBeTrue()
        ->and(Render::text($viewer->build()))->toContain('Project Acme is locked');

    unlockScreen($viewer);

    expect($viewer->showsLockScreen())->toBeFalse()
        ->and(containerLocked($this, 'acme'))->toBeFalse()
        ->and(Render::text($viewer->build()))->toContain('Overview')->toContain('Notes')->toContain('Review')
        ->and($backend->caller->transcript())->not->toContain('keyring password')
        ->and(serialize(array_map(fn ($v) => is_object($v) ? get_class($v) : $v, get_object_vars($data->unlocker))))->not->toContain('keyring password');
});

it('refuses a second TUI for the same container', function (): void {
    viewerOf($this, 'project', 'acme');

    expect(fn () => viewerOf($this, 'project', 'acme'))->toThrow(ServiceError::class, 'already open');
});

it('locks the container in the service on Esc, and when the TUI goes away', function (): void {
    [$viewer, , $backend] = viewerOf($this, 'project', 'acme');
    unlockScreen($viewer);

    Keys::press($viewer, KeyCode::Esc);
    expect($viewer->showsLockScreen())->toBeTrue()
        ->and(containerLocked($this, 'acme'))->toBeTrue();

    unlockScreen($viewer);
    expect(containerLocked($this, 'acme'))->toBeFalse();
    $backend->caller->client->disconnect();
    expect(containerLocked($this, 'acme'))->toBeTrue();
});

it('has no code while locked, and a code an AI can use after the unlock', function (): void {
    [$viewer, $data] = viewerOf($this, 'project', 'acme');
    expect($data->unlocker->code)->toBeNull();

    unlockScreen($viewer);
    $ai = $this->svc->client('mcp', 'claude-code');
    $ai->call('session.use', ['code' => $data->unlocker->code]);

    expect($ai->call('notes.index'))->toHaveKey('project')
        ->and($this->bells)->toBe([]);
});

it('writes a note in the TUI, reviewed at once, and approves what an AI wrote', function (): void {
    [$viewer, $data] = viewerOf($this, 'project', 'acme');
    unlockScreen($viewer);
    Keys::press($viewer, KeyCode::Tab);
    Keys::type($viewer, 'n');
    Keys::type($viewer, 'Runbook');
    Keys::press($viewer, KeyCode::Tab);
    Keys::type($viewer, 'ops');
    Keys::press($viewer, KeyCode::Tab);
    Keys::type($viewer, 'How we run it.');
    Keys::press($viewer, KeyCode::Tab);
    Keys::type($viewer, 'Step one.');
    Keys::press($viewer, KeyCode::Enter);
    Keys::type($viewer, 'Step two.');
    $viewer->handle(CharKeyEvent::new('s', KeyModifiers::CONTROL));
    $viewer->tick();

    $text = Render::text($viewer->build(), 110, 30);
    expect($text)->toContain('▾ ops (1)')->toContain('Runbook')->toContain('Step one.')->toContain('Step two.')
        ->and($data->review)->toBe([]);

    $ai = $this->svc->client('mcp', 'claude-code');
    $ai->call('session.use', ['code' => $data->unlocker->code]);
    $ai->call('notes.create', ['title' => 'From the AI', 'summary' => 'An AI note.', 'body' => 'Hello.']);
    $viewer->tick();
    expect(Render::text($viewer->build(), 110, 30))->toContain('◆')->toContain('Review (1)');

    Keys::press($viewer, KeyCode::Tab, 2);
    Keys::type($viewer, 'a');
    $viewer->tick();
    expect($data->review)->toBe([])
        ->and(Render::text($viewer->build(), 120, 30))->toContain('Nothing waits for your review.');
});

it('redraws a shared space in one project TUI when another project TUI changes it', function (): void {
    [$alpha, $alphaData] = viewerOf($this, 'project', 'acme');
    [$beta, $betaData] = viewerOf($this, 'project', 'beta');
    unlockScreen($alpha);
    unlockScreen($beta);
    $before = $betaData->version;

    $alphaData->act('notes.create', ['space' => 'team', 'title' => 'Shared', 'summary' => 'For both.', 'body' => 'x']);
    $beta->tick();

    expect($betaData->version)->toBeGreaterThan($before)
        ->and(collect($betaData->index['spaces'])->firstWhere('slug', 'team')['notes'][0]['path'])->toBe('Shared');
});

it('unlocks a linked space with its own password from the Spaces tab', function (): void {
    $records = OwnRecords::make('vault password');
    $this->cli->call('container.create', ['name' => 'Vault', 'kind' => 'space', 'protection' => 'own', 'encryption' => $records['encryption'], 'keypair' => $records['keypair']]);
    $this->cli->call('container.link', ['project' => 'acme', 'space' => 'vault']);
    [$viewer] = viewerOf($this, 'project', 'acme');
    unlockScreen($viewer);
    Keys::press($viewer, KeyCode::Tab, 2);
    Keys::press($viewer, KeyCode::Down);
    expect(Render::text($viewer->build()))->toContain('Vault')->toContain('🔒')->toContain('needs its own password');

    Keys::press($viewer, KeyCode::Enter);
    Keys::type($viewer, 'vault password');
    Keys::press($viewer, KeyCode::Enter);
    $viewer->tick();

    expect(containerLocked($this, 'vault'))->toBeFalse();
});

it('refuses a title, folder and summary change based on an older version, instead of overwriting', function (): void {
    [$viewer, $data] = viewerOf($this, 'project', 'acme');
    unlockScreen($viewer);
    $note = $data->act('notes.create', ['title' => 'Plan', 'summary' => 'Old summary.', 'body' => 'x'])['note'];
    $viewer->tick();
    Keys::press($viewer, KeyCode::Tab);
    Keys::type($viewer, 'e');
    Keys::type($viewer, 'My ');

    $data->act('notes.update', ['id' => $note['id'], 'summary' => 'Newer summary.', 'expected_updated_at' => $note['updated_at']]);
    $viewer->tick();
    $viewer->handle(CharKeyEvent::new('s', KeyModifiers::CONTROL));
    $viewer->tick();

    expect($data->backend->call('notes.get', ['id' => $note['id']])['note'])->toMatchArray(['summary' => 'Newer summary.', 'title' => 'Plan'])
        ->and($data->message->text())->toContain('This note was changed elsewhere');
});

it('lets Esc release the encrypted spaces a plain project holds, and keeps the project open', function (): void {
    $this->cli->call('container.create', ['name' => 'Open', 'kind' => 'project', 'protection' => 'none']);
    $this->cli->call('container.link', ['project' => 'open', 'space' => 'team']);
    [$viewer, $data] = viewerOf($this, 'project', 'open');
    expect($viewer->showsLockScreen())->toBeFalse();

    $data->unlocker->unlockSpace('team', UnlockCredentials::typed('keyring password'));
    $data->reload();
    $viewer->tick();
    expect(containerLocked($this, 'team'))->toBeFalse();

    Keys::press($viewer, KeyCode::Esc);
    expect(containerLocked($this, 'team'))->toBeTrue()
        ->and($viewer->showsLockScreen())->toBeFalse();
});

it('shows the code and the AI sessions at the top right while unlocked, and nothing while locked', function (): void {
    [$viewer, $data] = viewerOf($this, 'project', 'acme');
    $firstLine = fn (): string => explode("\n", Render::text($viewer->build(), 120))[0];
    expect($firstLine())->not->toContain('AI ');

    unlockScreen($viewer);
    $code = $data->unlocker->code;
    expect($firstLine())->toContain("AI {$code} · 0");

    $ai = $this->svc->client('mcp', 'claude-code');
    $ai->call('session.use', ['code' => $code]);
    $viewer->tick();
    expect($firstLine())->toContain("AI {$code} · 1")
        ->and(Render::text($viewer->build(), 120))->toContain('claude-code (says so itself)')->toContain('claude-code uses this viewer\'s code now');

    Keys::press($viewer, KeyCode::Esc);
    expect($firstLine())->not->toContain('AI ')
        ->and(Render::text($viewer->build(), 120))->not->toContain($code);

    unlockScreen($viewer);
    expect($data->unlocker->code)->not->toBe($code)
        ->and($firstLine())->toContain("AI {$data->unlocker->code} · 0");
});

it('hides the code with h and never draws it while hidden', function (): void {
    [$viewer, $data] = viewerOf($this, 'project', 'acme');
    unlockScreen($viewer);
    $code = $data->unlocker->code;

    Keys::type($viewer, 'h');
    expect(Render::text($viewer->build(), 120))->toContain('AI ••• · 0')->not->toContain($code);

    Keys::type($viewer, 'h');
    expect(Render::text($viewer->build(), 120))->toContain("AI {$code}");
});

it('drops an AI session with d twice and makes a new code with c, asking again when sessions would lose access', function (): void {
    [$viewer, $data] = viewerOf($this, 'project', 'acme');
    unlockScreen($viewer);
    $old = $data->unlocker->code;
    $first = $this->svc->client('mcp', 'claude-code');
    $second = $this->svc->client('mcp', 'codex');
    $first->call('session.use', ['code' => $old]);
    $second->call('session.use', ['code' => $old]);
    $viewer->tick();

    Keys::type($viewer, 'd');
    expect($data->sessions)->toHaveCount(2)
        ->and(Render::text($viewer->build(), 140))->toContain('Press d again to drop claude-code');
    Keys::type($viewer, 'd');
    $viewer->tick();
    expect(array_column($data->sessions, 'client'))->toBe(['codex'])
        ->and($first->client->error('notes.index')['reason'])->toBe('dropped');

    Keys::type($viewer, 'c');
    expect($data->unlocker->code)->toBe($old);
    Keys::type($viewer, 'c');
    $viewer->tick();
    expect($data->unlocker->code)->not->toBe($old)
        ->and($data->sessions)->toBe([])
        ->and($second->client->error('notes.index')['reason'])->toBe('renewed')
        ->and(Render::text($viewer->build(), 140))->toContain("AI {$data->unlocker->code} · 0");
});

it('forgets its code when the container is locked elsewhere', function (): void {
    [$viewer, $data] = viewerOf($this, 'project', 'acme');
    unlockScreen($viewer);
    expect($data->unlocker->code)->toBeString();

    $this->cli->call('lock', ['kind' => 'project', 'slug' => 'acme']);
    $viewer->tick();

    expect($data->unlocker->code)->toBeNull()
        ->and(explode("\n", Render::text($viewer->build(), 120))[0])->not->toContain('AI ');
});

it('clears a plain viewer\'s code on securenotes lock, named or all, and makes no new one until c', function (bool $named): void {
    $this->cli->call('container.create', ['name' => 'Open', 'kind' => 'project', 'protection' => 'none']);
    [$viewer, $data] = viewerOf($this, 'project', 'open');
    $old = $data->unlocker->code;
    expect($old)->toBeString()
        ->and(explode("\n", Render::text($viewer->build(), 120))[0])->toContain("AI {$old}");

    $this->cli->call('lock', $named ? ['kind' => 'project', 'slug' => 'open'] : []);
    $viewer->tick();
    $data->reload();
    $viewer->tick();

    expect($data->unlocker->code)->toBeNull()
        ->and(explode("\n", Render::text($viewer->build(), 120))[0])->not->toContain('AI ')
        ->and(Render::text($viewer->build(), 120))->toContain('press c to make one');

    Keys::type($viewer, 'c');
    $viewer->tick();
    expect($data->unlocker->code)->toBeString()->not->toBe($old);
})->with(['named' => [true], 'all' => [false]]);

it('keeps a new code when an older one\'s end arrives late', function (): void {
    [$viewer, $data] = viewerOf($this, 'project', 'acme');
    unlockScreen($viewer);
    Keys::press($viewer, KeyCode::Esc);
    // Unlock again before the viewer handled the event of the old code's end.
    $data->unlocker->unlock(UnlockCredentials::typed('keyring password'));
    $new = $data->unlocker->code;
    $viewer->tick();

    expect($data->unlocker->code)->toBe($new);
});

it('drops the session the first d named, also when the list moved before the second', function (): void {
    [$viewer, $data] = viewerOf($this, 'project', 'acme');
    unlockScreen($viewer);
    $first = $this->svc->client('mcp', 'claude-code');
    $second = $this->svc->client('mcp', 'codex');
    $first->call('session.use', ['code' => $data->unlocker->code]);
    $second->call('session.use', ['code' => $data->unlocker->code]);
    $viewer->tick();

    Keys::type($viewer, 'd');
    // claude-code leaves between the presses: codex moves into the selected row.
    $first->client->disconnect();
    $viewer->tick();
    Keys::type($viewer, 'd');
    $viewer->tick();

    expect(array_column($data->sessions, 'client'))->toBe(['codex'])
        ->and(Render::text($viewer->build(), 140))->toContain('already left');
});

it('cancels an armed drop when the code changed before the second press, and asks again', function (): void {
    [$viewer, $data] = viewerOf($this, 'project', 'acme');
    unlockScreen($viewer);
    $first = $this->svc->client('mcp', 'claude-code');
    $first->call('session.use', ['code' => $data->unlocker->code]);
    $viewer->tick();
    Keys::type($viewer, 'd');

    // The code changes (a lock and unlock; a reconnect does the same) and another session binds to the new one.
    Keys::press($viewer, KeyCode::Esc);
    unlockScreen($viewer);
    $second = $this->svc->client('mcp', 'codex');
    $second->call('session.use', ['code' => $data->unlocker->code]);
    $viewer->tick();
    Keys::type($viewer, 'd');
    $viewer->tick();

    expect(array_column($data->sessions, 'client'))->toBe(['codex'])
        ->and(Render::text($viewer->build(), 140))->toContain('Press d again to drop codex');
});

it('shows an AI\'s project info request in full before it is saved on a', function (): void {
    $this->cli->call('container.create', ['name' => 'Gamma', 'kind' => 'project', 'protection' => 'keyring', 'template' => 'conneqt']);
    [$viewer, $data] = viewerOf($this, 'project', 'gamma');
    unlockScreen($viewer);
    $ai = $this->svc->client('mcp', 'claude-code');
    $ai->call('session.use', ['code' => $data->unlocker->code]);
    $field = collect($ai->call('project_info.get')['fields'])->firstWhere('type', 'text');
    $long = 'Mattech Holding B.V., Keizersgracht 123, Amsterdam, the one with the very long registered name';
    $preview = $ai->call('project_info.update', ['values' => [$field['key'] => $long]]);
    $ai->call('project_info.update', ['values' => [$field['key'] => $long], 'confirmation' => $preview['confirmation']]);
    $viewer->tick();

    expect(Render::text($viewer->build(), 140))->toContain('Project info (1)')->toContain('An AI asks to change the project info');
    Keys::press($viewer, KeyCode::Tab, 5);
    expect(Render::text($viewer->build(), 140))->toContain('claude-code (says so itself): Change');

    // The first a opens the whole change; nothing is saved yet.
    Keys::type($viewer, 'a');
    $full = Render::text($viewer->build(), 140, 40);
    expect($full)->toContain('Would become:')->toContain($long)
        ->and($data->infoRequests)->toHaveCount(1);

    // Esc closes the view without locking; the second a in the view saves.
    Keys::press($viewer, KeyCode::Esc);
    expect($viewer->showsLockScreen())->toBeFalse();
    Keys::type($viewer, 'a');
    Keys::type($viewer, 'a');
    $viewer->tick();
    expect($data->infoRequests)->toBe([])
        ->and(collect($data->info['fields'])->firstWhere('key', $field['key'])['value'])->toBe($long);
});

it('wraps a request\'s text on characters, never inside one, also without spaces', function (): void {
    [, $data] = viewerOf($this, 'project', 'acme');
    $tab = new InfoTab($data);
    $wrap = fn (string $text, int $width): array => (fn (): array => $this->wrap($text, $width))->call($tab);
    $cjk = str_repeat('東京都港区六本木一丁目', 6);
    $mixed = 'Café déjà vu: '.str_repeat('naïve—', 12).' 👩‍💻 done';

    foreach ([$cjk => 17, $mixed => 13] as $text => $width) {
        $lines = $wrap($text, $width);
        foreach ($lines as $line) {
            expect(mb_check_encoding($line, 'UTF-8'))->toBeTrue()
                ->and(mb_strwidth($line))->toBeLessThanOrEqual($width);
        }
        expect(str_replace(' ', '', implode('', $lines)))->toBe(str_replace(' ', '', $text));
    }
    expect(count($wrap($cjk, 17)))->toBeGreaterThan(1);
});
