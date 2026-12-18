<?php

declare(strict_types=1);

use App\SecureNotes\Client\KeyringEditor;
use App\SecureNotes\Client\Unlocker;
use App\SecureNotes\Containers\ContainerKeys;
use App\SecureNotes\Containers\ContainerPaths;
use App\SecureNotes\Containers\ContainerStore;
use App\SecureNotes\Crypto\CryptoService;
use App\SecureNotes\Crypto\Keyring\Keyring;
use App\SecureNotes\Crypto\Unlock\UnlockCredentials;
use App\SecureNotes\Enums\ContainerKind;
use App\SecureNotes\Server\Access\ViewerCodes;
use Tests\Support\InProcess;
use Tests\Support\RecordingCaller;

beforeEach(function (): void {
    $this->svc = new InProcess;
    $this->cli = $this->svc->client('cli');
    (new KeyringEditor($this->cli))->create('keyring password');
    $this->cli->call('container.create', ['name' => 'Acme', 'kind' => 'project', 'protection' => 'keyring']);
    $this->cli->call('container.create', ['name' => 'Other', 'kind' => 'project', 'protection' => 'keyring']);
    $this->cli->call('container.create', ['name' => 'Team', 'kind' => 'space', 'protection' => 'keyring']);
    $this->cli->call('container.create', ['name' => 'Docs', 'kind' => 'space', 'protection' => 'keyring']);
    $this->cli->call('container.link', ['project' => 'acme', 'space' => 'team', 'mode' => 'write']);
    $this->cli->call('container.link', ['project' => 'acme', 'space' => 'docs']);

    $this->viewer = $this->svc->client('viewer');
    $this->tui = new Unlocker($this->viewer);
    $this->tui->open('project', 'acme');
    $this->tui->unlock(UnlockCredentials::typed('keyring password'));

    $this->ai = $this->svc->client('mcp', 'claude-code');
});

/**
 * Has the dashboard approve an access token for $ai to acme; returns the keys the AI opened.
 *
 * @return array<string, string>
 */
function codesTokenFor(InProcess $svc, RecordingCaller $ai, string $duration = '1h'): array
{
    $crypto = new CryptoService;
    $dashboard = $svc->client('dashboard');
    $pair = $crypto->generateKeypair();
    $request = $ai->call('access.request', ['project' => 'acme', 'duration' => $duration, 'reason' => 'Read it.', 'public_key' => base64_encode($pair['public'])]);
    $listed = collect($dashboard->call('access.list')['requests'])->firstWhere('code', $request['code']);
    $keyring = app(Keyring::class)->unlock(UnlockCredentials::typed('keyring password'));
    $seals = [];
    foreach (['acme' => ContainerKind::Project, 'team' => ContainerKind::Space] as $slug => $kind) {
        $config = app(ContainerStore::class)->find($slug, $kind);
        $seals[$config->id] = base64_encode($crypto->seal((string) app(ContainerKeys::class)->masterKey($config, $keyring), base64_decode($listed['public_key'])));
    }
    $keyring->wipe();
    $dashboard->call('access.approve', ['id' => $request['code'], 'seals' => $seals]);

    return array_map(fn (string $seal): string => base64_encode((string) $crypto->unseal(base64_decode($seal), $pair['public'], $pair['secret'])), $ai->call('access.token')['seals']);
}

it('gives an unlocked viewer a code in the XXX-YYY shape, a locked one none, and a new code on every unlock', function (): void {
    $first = $this->tui->code;
    expect($first)->toMatch('/^[ABCDEFGHJKMNPQRSTUVWXYZ23456789]{3}-[ABCDEFGHJKMNPQRSTUVWXYZ23456789]{3}$/');

    $this->tui->lock();
    expect($this->tui->code)->toBeNull()
        ->and($this->viewer->client->error('tui.code.renew')['code'])->toBe('refused');

    $this->tui->unlock(UnlockCredentials::typed('keyring password'));
    expect($this->tui->code)->toBeString()->not->toBe($first);

    // A refresh of the same container keeps the code.
    $code = $this->tui->code;
    $this->tui->refresh();
    expect($this->tui->code)->toBe($code);
});

it('gives a plain container\'s viewer a code when it opens', function (): void {
    $this->cli->call('container.create', ['name' => 'Open', 'kind' => 'project', 'protection' => 'none']);
    $open = new Unlocker($this->svc->client('viewer'));
    $open->open('project', 'open');

    expect($open->code)->toBeString();
    $this->ai->call('session.use', ['code' => $open->code]);
    expect($this->ai->call('notes.index'))->toHaveKey('project');
});

it('binds a code to its own container only: a project with its linked spaces by mode, a space alone', function (): void {
    $answer = $this->ai->call('session.use', ['code' => strtolower(str_replace('-', '', $this->tui->code))]);
    expect($answer['target']['slug'])->toBe('acme')
        ->and($answer['via'])->toBe('code')
        ->and(collect($answer['spaces'])->pluck('mode', 'slug')->sortKeys()->all())->toBe(['docs' => 'read', 'team' => 'write']);

    $note = $this->ai->call('notes.create', ['space' => 'team', 'title' => 'Plan', 'summary' => 'x', 'body' => 'y']);
    expect($note['note']['title'])->toBe('Plan')
        ->and($this->ai->client->error('notes.create', ['space' => 'docs', 'title' => 'Doc', 'summary' => 'x', 'body' => 'y'])['code'])->toBe('invalid');

    $space = new Unlocker($this->svc->client('viewer'));
    $space->open('space', 'team');
    $other = $this->svc->client('mcp', 'codex');
    $picked = $other->call('session.use', ['code' => $space->code]);
    expect($picked['target']['slug'])->toBe('team')
        ->and($picked['spaces'])->toBe([])
        ->and($other->call('notes.index'))->toHaveKey('space');
});

it('lets several sessions use one code; the viewer lists them, drops one, and a renew ends them all', function (): void {
    $codex = $this->svc->client('mcp', 'codex');
    $this->ai->call('session.use', ['code' => $this->tui->code]);
    $codex->call('session.use', ['code' => $this->tui->code]);

    $sessions = $this->viewer->call('tui.ai.list')['sessions'];
    expect(array_column($sessions, 'client'))->toBe(['claude-code', 'codex'])
        ->and($sessions[0])->toHaveKeys(['id', 'client', 'since', 'last_call'])
        ->and($this->viewer->events('ai.bound'))->toHaveCount(2);

    $this->viewer->call('tui.ai.drop', ['id' => $sessions[1]['id']]);
    $ended = $codex->client->error('notes.index');
    expect($ended['code'])->toBe('code_ended')
        ->and($ended['reason'])->toBe('dropped')
        ->and($codex->client->error('notes.index')['code'])->toBe('no_target')
        ->and($this->ai->call('notes.index'))->toHaveKey('project');

    $old = $this->tui->code;
    $new = $this->tui->renewCode();
    expect($new)->not->toBe($old)
        ->and($this->ai->client->error('notes.index')['reason'])->toBe('renewed')
        ->and($this->ai->client->error('session.use', ['code' => $old])['code'])->toBe('code_invalid');
    $this->ai->call('session.use', ['code' => $new]);
    expect($this->viewer->call('tui.ai.list')['sessions'])->toHaveCount(1);
});

it('ends the code and its sessions on each kind of lock and when the viewer goes', function (string $how, string $reason): void {
    $this->ai->call('session.use', ['code' => $this->tui->code]);

    match ($how) {
        'esc' => $this->tui->lock(),
        'idle' => (function (): void {
            $this->svc->now += 1801;
            $this->svc->timers->tick();
        })(),
        'cli' => $this->cli->call('lock', ['kind' => 'project', 'slug' => 'acme']),
        'cli-all' => $this->cli->call('lock'),
        'exit' => $this->viewer->client->disconnect(),
    };

    $ended = $this->ai->client->error('notes.index');
    expect($ended['code'])->toBe('code_ended')
        ->and($ended['reason'])->toBe($reason)
        ->and($this->ai->client->error('notes.index')['code'])->toBe('no_target')
        ->and($this->svc->state()->codes->summary())->toBe([]);
})->with([
    'Esc' => ['esc', 'locked'],
    'the idle lock' => ['idle', 'locked'],
    'securenotes lock on it' => ['cli', 'locked'],
    'securenotes lock' => ['cli-all', 'locked'],
    'the viewer exits' => ['exit', 'exited'],
]);

it('ends a space viewer\'s code on Esc although the space stays unlocked for the project', function (): void {
    $spaceViewer = $this->svc->client('viewer');
    $space = new Unlocker($spaceViewer);
    $space->open('space', 'team');
    $this->ai->call('session.use', ['code' => $space->code]);

    $space->lock();

    expect($this->ai->client->error('notes.index')['reason'])->toBe('locked')
        ->and(collect($this->cli->call('container.list')['containers'])->firstWhere('slug', 'team')['locked'])->toBeFalse();
});

it('refuses a pick by slug without a token, also while the viewer is open and unlocked', function (): void {
    expect($this->ai->client->error('session.use', ['kind' => 'project', 'slug' => 'acme'])['code'])->toBe('code_needed')
        ->and($this->ai->client->error('session.use', ['kind' => 'space', 'slug' => 'team'])['code'])->toBe('code_needed')
        ->and($this->ai->client->error('notes.index')['code'])->toBe('no_target');
});

it('lets a token come first: no code needed while it lasts, the code binds after it ended', function (): void {
    $keys = codesTokenFor($this->svc, $this->ai);
    $this->tui->lock();

    // The token works without a viewer.
    $this->ai->call('session.use', ['kind' => 'project', 'slug' => 'acme']);
    expect($this->ai->call('notes.index', ['access_keys' => $keys]))->toHaveKey('project');

    $this->tui->unlock(UnlockCredentials::typed('keyring password'));
    $answer = $this->ai->call('session.use', ['code' => $this->tui->code]);
    expect($answer['via'])->toBe('token')
        ->and($answer['token_first'])->toBeTrue()
        ->and($this->viewer->call('tui.ai.list')['sessions'])->toBe([])
        ->and(fn () => $this->ai->call('notes.create', ['access_keys' => $keys, 'title' => 'Own', 'summary' => 'x', 'body' => 'y']))->toThrow(Exception::class, 'never written with an access token');

    $this->svc->now += 3601;
    $this->viewer->call('tui.activity');
    $answer = $this->ai->call('session.use', ['code' => $this->tui->code]);
    expect($answer['via'])->toBe('code')
        ->and($this->ai->call('notes.create', ['title' => 'Own', 'summary' => 'x', 'body' => 'y'])['note']['title'])->toBe('Own');
});

it('never makes a call wait: a locked linked space answers at once', function (): void {
    $this->cli->call('container.link', ['project' => 'other', 'space' => 'team', 'mode' => 'read']);
    $otherViewer = new Unlocker($this->svc->client('viewer'));
    $otherViewer->open('project', 'other');
    $this->tui->lock();
    $otherViewer->unlock(UnlockCredentials::typed('keyring password'));
    $this->ai->call('session.use', ['code' => $otherViewer->code]);

    // Team was unlocked through acme when other opened, so other did not unlock it; acme's lock wiped it.
    $id = $this->ai->send('notes.list', ['space' => 'team']);
    expect($this->ai->answer($id)['error']['code'])->toBe('locked')
        ->and($this->svc->state()->codes->summary())->toBe([['kind' => 'project', 'slug' => 'other', 'sessions' => 1]]);
});

it('limits wrong codes per connection and across the service', function (): void {
    for ($i = 0; $i < ViewerCodes::WRONG_PER_CONNECTION; $i++) {
        expect($this->ai->client->error('session.use', ['code' => 'AAA-AAA'])['code'])->toBe('code_invalid');
    }
    $limited = $this->ai->client->error('session.use', ['code' => $this->tui->code]);
    expect($limited['code'])->toBe('code_limited')
        ->and($limited['retry_after_seconds'])->toBe(60);

    $this->svc->now += 61;
    expect($this->ai->call('session.use', ['code' => $this->tui->code])['via'])->toBe('code');

    for ($i = 0; $i < ViewerCodes::WRONG_PER_SERVICE; $i++) {
        $this->svc->client('mcp', "guess-{$i}")->client->error('session.use', ['code' => 'BBB-BBB']);
    }
    expect($this->svc->client('mcp', 'late')->client->error('session.use', ['code' => $this->tui->code])['code'])->toBe('code_limited')
        ->and($this->viewer->events('code.limited'))->toHaveCount(1);
});

it('shows an AI whether each viewer is unlocked and whether it holds a token, and checks only its own pick', function (): void {
    $list = collect($this->ai->call('container.list')['containers'])->keyBy('slug');
    expect($list['acme'])->toMatchArray(['viewer_unlocked' => true, 'token' => false])
        ->and($list['other'])->toMatchArray(['viewer_unlocked' => false, 'token' => false])
        ->and(collect($this->cli->call('container.list')['containers'])->firstWhere('slug', 'acme'))->not->toHaveKey('viewer_unlocked');

    $this->ai->call('session.use', ['code' => $this->tui->code]);
    expect($this->ai->call('container.check', ['kind' => 'project', 'slug' => 'acme'])['unlocked'])->toBeTrue()
        ->and($this->ai->client->error('container.check', ['kind' => 'project', 'slug' => 'other'])['code'])->toBe('refused');
});

it('never puts the code in a log, an event, the status or another client\'s answer', function (): void {
    $code = $this->tui->code;
    $plain = str_replace('-', '', $code);
    $this->ai->call('session.use', ['code' => $code]);
    $this->ai->call('notes.index');
    $this->viewer->call('tui.ai.list');
    $status = $this->cli->call('status');

    $logs = (string) file_get_contents($this->home.'/log.jsonl').(string) @file_get_contents($this->home.'/log/securenotes.log');
    $events = json_encode($this->viewer->client->events()).json_encode($this->cli->client->events()).json_encode($this->ai->client->events());
    $aiAnswers = (fn (): array => $this->received)->call($this->ai->client);

    expect($status['codes'])->toBe([['kind' => 'project', 'slug' => 'acme', 'sessions' => 1]])
        ->and(json_encode($status))->not->toContain($code)->not->toContain($plain)
        ->and($logs)->not->toContain($code)->not->toContain($plain)
        ->and($events)->not->toContain($code)->not->toContain($plain)
        ->and(json_encode($aiAnswers))->not->toContain($code)->not->toContain($plain)
        ->and($this->cli->transcript())->not->toContain($code);
});

it('ends the code of a viewer without a password on securenotes lock, named or all', function (string $kind, bool $named): void {
    $this->cli->call('container.create', ['name' => 'Open', 'kind' => $kind, 'protection' => 'none']);
    $open = new Unlocker($this->svc->client('viewer'));
    $open->open($kind, 'open');
    $this->ai->call('session.use', ['code' => $open->code]);

    $this->cli->call('lock', $named ? ['kind' => $kind, 'slug' => 'open'] : []);

    expect($this->ai->client->error('notes.index')['reason'])->toBe('locked')
        ->and(array_column($this->svc->state()->codes->summary(), 'slug'))->not->toContain('open');
})->with([
    'a plain project, named' => ['project', true],
    'a plain project, all' => ['project', false],
    'a plain space, named' => ['space', true],
    'a plain space, all' => ['space', false],
]);

it('never issues a code twice in a service run, also not one that ended', function (): void {
    $sequence = ['AAA-AAA', 'AAA-AAA', 'BBB-BBB', 'AAA-AAA', 'BBB-BBB', 'CCC-CCC'];
    $codes = new ViewerCodes(fn (): int => 1_800_000_000, function () use (&$sequence): string {
        return array_shift($sequence);
    });

    $first = $codes->issue(1, 'project:acme', $this->svc->service);
    $second = $codes->issue(2, 'project:other', $this->svc->service);
    $codes->end(1, 'locked', $this->svc->service);
    $third = $codes->issue(1, 'project:acme', $this->svc->service);

    expect([$first, $second, $third])->toBe(['AAA-AAA', 'BBB-BBB', 'CCC-CCC'])
        ->and($sequence)->toBe([]);
});

it('gives codes and sessions ids that do not repeat in a new service run', function (): void {
    $runs = [];
    foreach ([1, 2] as $run) {
        $codes = new ViewerCodes(fn (): int => 1_800_000_000, fn (): string => 'AAA-AAA');
        $codes->issue(1, 'project:acme', $this->svc->service);
        $binding = $codes->bind(7, 'claude-code', 'AAA-AAA', $this->svc->service);
        $runs[$run] = [$codes->idOf(1), $binding->id];
    }

    expect($runs[1][0])->not->toBe($runs[2][0])
        ->and($runs[1][1])->not->toBe($runs[2][1]);
});

it('seals a new keyring container only to a public key a client checked this run', function (): void {
    $state = $this->svc->state();
    $path = app(ContainerPaths::class)->keyring();

    // As after a restart: nothing checked yet.
    $state->verifiedKeyringKey = null;
    expect($this->cli->client->error('container.create', ['name' => 'Newclient', 'kind' => 'project', 'protection' => 'keyring'])['code'])->toBe('keyring_unverified')
        ->and($this->cli->call('status')['keyring']['checked'])->toBeFalse();

    // A key keyring.json does not hold is refused; the right one is taken.
    expect($this->cli->client->error('keyring.verified', ['public_key' => base64_encode(random_bytes(32))])['code'])->toBe('refused');
    $public = json_decode((string) file_get_contents($path), true)['keypair']['public'];
    $this->cli->call('keyring.verified', ['public_key' => $public]);
    expect($this->cli->call('container.create', ['name' => 'Newclient', 'kind' => 'project', 'protection' => 'keyring'])['container']['slug'])->toBe('newclient');

    // keyring.json changed afterwards: refused again, also for a protection change to the keyring.
    $data = json_decode((string) file_get_contents($path), true);
    $data['keypair']['public'] = base64_encode((new CryptoService)->generateKeypair()['public']);
    file_put_contents($path, json_encode($data));
    expect($this->cli->client->error('container.create', ['name' => 'Second', 'kind' => 'project', 'protection' => 'keyring'])['code'])->toBe('keyring_unverified');
    $this->cli->call('container.create', ['name' => 'Plain', 'kind' => 'project', 'protection' => 'none']);
    $plain = new Unlocker($plainViewer = $this->svc->client('viewer'));
    $plain->open('project', 'plain');
    expect($plainViewer->client->error('container.protection', ['kind' => 'project', 'slug' => 'plain', 'protection' => 'keyring'])['code'])->toBe('keyring_unverified');
});

it('marks a note an AI wrote straight on a space as written by that AI, until the user changes it', function (): void {
    $spaceViewer = $this->svc->client('viewer');
    $space = new Unlocker($spaceViewer);
    $space->open('space', 'team');
    $this->ai->call('session.use', ['code' => $space->code]);
    $note = $this->ai->call('notes.create', ['title' => 'Standard', 'summary' => 'A standard.', 'body' => 'Use Pint.'])['note'];

    expect($note['written_by_ai'])->toBe('claude-code')
        ->and($this->ai->call('notes.index')['space']['notes'][0]['written_by_ai'])->toBe('claude-code');

    // Read through the project, the mark is there too.
    $byProject = $this->svc->client('mcp', 'codex');
    $byProject->call('session.use', ['code' => $this->tui->code]);
    $team = collect($byProject->call('notes.index')['spaces'])->firstWhere('slug', 'team');
    expect($team['notes'][0]['written_by_ai'])->toBe('claude-code');

    $spaceViewer->call('notes.update', ['id' => $note['id'], 'body' => 'Use Pint and Rector.', 'expected_updated_at' => $note['updated_at']]);
    expect($this->ai->call('notes.index')['space']['notes'][0])->not->toHaveKey('written_by_ai');
});
