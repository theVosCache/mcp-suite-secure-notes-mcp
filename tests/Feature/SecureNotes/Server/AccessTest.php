<?php

declare(strict_types=1);

use App\SecureNotes\Client\KeyringEditor;
use App\SecureNotes\Client\OwnRecords;
use App\SecureNotes\Client\Unlocker;
use App\SecureNotes\Containers\ContainerKeys;
use App\SecureNotes\Containers\ContainerSession;
use App\SecureNotes\Containers\ContainerStore;
use App\SecureNotes\Crypto\CryptoService;
use App\SecureNotes\Crypto\Keyring\Keyring;
use App\SecureNotes\Crypto\Unlock\UnlockCredentials;
use App\SecureNotes\Crypto\Vault\ReadOnlyVault;
use App\SecureNotes\Enums\ContainerKind;
use App\SecureNotes\Exceptions\SessionLocked;
use App\SecureNotes\Mcp\McpSession;
use App\SecureNotes\Tui\Dashboard\AccessTab;
use App\SecureNotes\Tui\Dashboard\DashboardData;
use PhpTui\Term\Event\CharKeyEvent;
use PhpTui\Term\KeyCode;
use PhpTui\Term\KeyModifiers;
use Tests\Support\InProcess;
use Tests\Support\InProcessBackend;
use Tests\Support\RecordingCaller;
use TheVosCache\McpSuite\Service\Client\ServiceClient;
use TheVosCache\McpSuite\Service\Server\Call;
use TheVosCache\McpSuite\Service\Server\ServiceDefinition;
use TheVosCache\McpSuite\Service\Server\ServiceError;
use TheVosCache\McpSuite\Tui\Testing\Keys;

beforeEach(function (): void {
    $this->svc = new InProcess;
    $this->cli = $this->svc->client('cli');
    (new KeyringEditor($this->cli))->create('keyring password');
    $this->cli->call('container.create', ['name' => 'Acme', 'kind' => 'project', 'protection' => 'keyring']);
    $this->cli->call('container.create', ['name' => 'Team', 'kind' => 'space', 'protection' => 'keyring']);
    $this->cli->call('container.create', ['name' => 'Docs', 'kind' => 'space', 'protection' => 'keyring']);
    $this->cli->call('container.link', ['project' => 'acme', 'space' => 'team', 'mode' => 'write']);
    $this->cli->call('container.link', ['project' => 'acme', 'space' => 'docs']);
    $this->crypto = new CryptoService;
    $this->ai = $this->svc->client('mcp', 'claude-code');
    $this->dashboard = $this->svc->client('dashboard');
});

/**
 * Asks for access as an MCP process would and has the dashboard approve it; returns the keys the AI opened.
 *
 * @return array<string, string> container id => base64 master key
 */
function approvedKeys(object $test, RecordingCaller $ai, string $duration = '8h'): array
{
    $pair = $test->crypto->generateKeypair();
    $request = $ai->call('access.request', ['project' => 'acme', 'duration' => $duration, 'reason' => 'Read the runbook.', 'public_key' => base64_encode($pair['public'])]);
    $listed = collect($test->dashboard->call('access.list')['requests'])->firstWhere('code', $request['code']);
    $keyring = app(Keyring::class)->unlock(UnlockCredentials::typed('keyring password'));
    $seals = [];
    foreach (['acme' => ContainerKind::Project, 'team' => ContainerKind::Space, 'docs' => ContainerKind::Space] as $slug => $kind) {
        $config = app(ContainerStore::class)->find($slug, $kind);
        $seals[$config->id] = base64_encode($test->crypto->seal((string) app(ContainerKeys::class)->masterKey($config, $keyring), base64_decode($listed['public_key'])));
    }
    $keyring->wipe();
    $test->dashboard->call('access.approve', ['id' => $request['code'], 'seals' => $seals]);
    $token = $ai->call('access.token');

    return array_map(fn (string $seal): string => base64_encode((string) $test->crypto->unseal(base64_decode($seal), $pair['public'], $pair['secret'])), $token['seals']);
}

it('lets an approved AI read a locked project and its spaces without a TUI, the project read-only', function (): void {
    $keys = approvedKeys($this, $this->ai);
    $this->ai->call('session.use', ['kind' => 'project', 'slug' => 'acme']);

    // Without its keys a token session has no other way in: there is no viewer code.
    expect($this->ai->client->error('notes.index')['code'])->toBe('code_needed');

    $index = $this->ai->call('notes.index', ['access_keys' => $keys]);
    $inTeam = $this->ai->call('notes.create', ['access_keys' => $keys, 'space' => 'team', 'title' => 'Plan', 'summary' => 'x', 'body' => 'y']);

    expect($index)->toHaveKey('project')
        ->and($inTeam['note']['title'])->toBe('Plan')
        ->and(fn () => $this->ai->call('notes.create', ['access_keys' => $keys, 'title' => 'Own', 'summary' => 'x', 'body' => 'y']))->toThrow(ServiceError::class, 'never written with an access token')
        ->and(fn () => $this->ai->call('notes.create', ['access_keys' => $keys, 'space' => 'docs', 'title' => 'Doc', 'summary' => 'x', 'body' => 'y']))->toThrow(ServiceError::class, 'may only read')
        ->and($this->svc->state()->allHeld())->toBe([])
        ->and(collect($this->cli->call('container.list')['containers'])->firstWhere('slug', 'acme')['locked'])->toBeTrue();
});

it('hands the seals out once, logs token calls without the keys, and keeps no key after a call', function (): void {
    $keys = approvedKeys($this, $this->ai);
    $this->ai->call('session.use', ['kind' => 'project', 'slug' => 'acme']);
    $this->ai->call('notes.index', ['access_keys' => $keys]);

    $log = (string) file_get_contents($this->home.'/log.jsonl');
    expect($this->ai->call('access.token')['seals'])->toBe([])
        ->and($log)->toContain('"access":')
        ->and($log)->not->toContain(array_values($keys)[0])
        ->and($this->svc->state()->sessionOf(app(ContainerStore::class)->find('acme')))->toBeNull();
});

it('refuses the keys from another connection, after expiry, after a revoke, and after the AI went away', function (): void {
    $keys = approvedKeys($this, $this->ai, '1h');
    $this->ai->call('session.use', ['kind' => 'project', 'slug' => 'acme']);
    // Another connection holds no token: it cannot pick the project, nor use the keys.
    $other = $this->svc->client('mcp', 'claude-code');
    expect($other->client->error('session.use', ['kind' => 'project', 'slug' => 'acme'])['code'])->toBe('code_needed')
        ->and($other->client->error('notes.index', ['access_keys' => $keys])['code'])->toBe('no_target');

    $this->svc->now += 3601;
    expect(fn () => $this->ai->call('notes.index', ['access_keys' => $keys]))->toThrow(ServiceError::class, 'access token');

    $second = $this->svc->client('mcp', 'claude-code');
    $keys = approvedKeys($this, $second);
    $second->call('session.use', ['kind' => 'project', 'slug' => 'acme']);
    $token = $this->dashboard->call('access.list')['tokens'][0];
    $this->dashboard->call('access.revoke', ['id' => $token['id']]);
    expect(fn () => $second->call('notes.index', ['access_keys' => $keys]))->toThrow(ServiceError::class, 'access token');

    $third = $this->svc->client('mcp', 'claude-code');
    approvedKeys($this, $third);
    expect($this->dashboard->call('access.list')['tokens'])->toHaveCount(1);
    $third->client->disconnect();
    expect($this->dashboard->call('access.list')['tokens'])->toBe([]);
});

it('refuses a request for a plain project, a bad duration, and a second request from one session', function (): void {
    $this->cli->call('container.create', ['name' => 'Open', 'kind' => 'project', 'protection' => 'none']);
    $public = base64_encode($this->crypto->generateKeypair()['public']);

    expect(fn () => $this->ai->call('access.request', ['project' => 'open', 'duration' => '8h', 'public_key' => $public]))->toThrow(ServiceError::class, 'no password')
        ->and(fn () => $this->ai->call('access.request', ['project' => 'acme', 'duration' => 'forever', 'public_key' => $public]))->toThrow(ServiceError::class, 'duration');

    $this->ai->call('access.request', ['project' => 'acme', 'duration' => '8h', 'public_key' => $public]);
    expect(fn () => $this->ai->call('access.request', ['project' => 'acme', 'duration' => '8h', 'public_key' => $public]))->toThrow(ServiceError::class, 'already waits');
});

it('drops a request after 15 minutes, and lets only the dashboard approve', function (): void {
    $public = base64_encode($this->crypto->generateKeypair()['public']);
    $request = $this->ai->call('access.request', ['project' => 'acme', 'duration' => '8h', 'public_key' => $public]);

    expect($this->ai->client->error('access.approve', ['id' => $request['code'], 'seals' => []])['code'])->toBe('refused');
    $this->svc->now += 901;
    expect($this->dashboard->call('access.list')['requests'])->toBe([]);
});

it('stops opening a space with an old key after its protection changed, so nothing unreadable is written', function (): void {
    $keys = approvedKeys($this, $this->ai);
    $this->ai->call('session.use', ['kind' => 'project', 'slug' => 'acme']);
    $team = new Unlocker($viewer = $this->svc->client('viewer'));
    $team->open('space', 'team');
    $team->unlock(UnlockCredentials::typed('keyring password'));
    $viewer->call('container.protection', ['kind' => 'space', 'slug' => 'team', 'protection' => 'none']);
    $viewer->call('container.protection', ['kind' => 'space', 'slug' => 'team', 'protection' => 'keyring']);
    $viewer->client->disconnect();

    expect(fn () => $this->ai->call('notes.create', ['access_keys' => $keys, 'space' => 'team', 'title' => 'Late', 'summary' => 'x', 'body' => 'y']))->toThrow(ServiceError::class, 'no longer opens');
    expect(glob($this->home.'/spaces/team/vault.3/*'))->toBe([]);

    // The index still works: the changed space only shows as locked.
    $index = $this->ai->call('notes.index', ['access_keys' => $keys]);
    expect(collect($index['spaces'])->firstWhere('slug', 'team'))->toMatchArray(['locked' => true]);
});

it('refuses a key that does not open the container', function (): void {
    $keys = approvedKeys($this, $this->ai);
    $this->ai->call('session.use', ['kind' => 'project', 'slug' => 'acme']);
    $project = app(ContainerStore::class)->find('acme');
    $keys[$project->id] = base64_encode(random_bytes(32));

    expect(fn () => $this->ai->call('notes.index', ['access_keys' => $keys]))->toThrow(ServiceError::class, 'does not open it');
});

it('wipes the key behind a read-only session after a token call', function (): void {
    $keys = approvedKeys($this, $this->ai);
    $this->ai->call('session.use', ['kind' => 'project', 'slug' => 'acme']);
    $state = $this->svc->state();
    $kept = null;
    $call = new Call('notes.index', ['access_keys' => $keys], (fn () => $this->connection)->call($this->ai->client), $this->svc->service);
    $state->whenUnlocked($call, app(ContainerStore::class)->find('acme'), function (ContainerSession $session) use (&$kept): array {
        $kept = $session->vault();

        return [];
    });

    expect($kept)->toBeInstanceOf(ReadOnlyVault::class)
        ->and(fn () => $kept->ids())->toThrow(SessionLocked::class);
});

it('keeps the waiting request\'s key pair when a second request is refused', function (): void {
    $session = new McpSession(app(ServiceDefinition::class));
    $bridge = $this->ai;
    (fn () => $this->service = new class($bridge) extends ServiceClient
    {
        public function __construct(private RecordingCaller $caller) {}

        public function call(string $method, array $params = [], float $timeout = 15.0): array
        {
            return $this->caller->call($method, $params);
        }
    })->call($session);

    $first = $session->requestAccess('acme', '8h', 'first');
    expect(fn () => $session->requestAccess('acme', '1d', 'second'))->toThrow(ServiceError::class, 'already waits');

    $listed = collect($this->dashboard->call('access.list')['requests'])->firstWhere('code', $first['code']);
    $keyring = app(Keyring::class)->unlock(UnlockCredentials::typed('keyring password'));
    $config = app(ContainerStore::class)->find('acme');
    $seal = base64_encode($this->crypto->seal((string) app(ContainerKeys::class)->masterKey($config, $keyring), base64_decode($listed['public_key'])));
    $keyring->wipe();
    $this->dashboard->call('access.approve', ['id' => $first['code'], 'seals' => [$config->id => $seal]]);

    expect($session->accessStatus()['holding_keys_for'])->toBe('acme');
});

it('writes refused token calls to the call log', function (): void {
    $keys = approvedKeys($this, $this->ai, '1h');
    $this->ai->call('session.use', ['kind' => 'project', 'slug' => 'acme']);
    $this->svc->now += 3601;
    expect(fn () => $this->ai->call('notes.index', ['access_keys' => $keys]))->toThrow(ServiceError::class);

    $keys = approvedKeys($this, $this->ai);
    $this->ai->call('session.use', ['kind' => 'project', 'slug' => 'acme']);
    $bad = $keys;
    $bad[app(ContainerStore::class)->find('acme')->id] = base64_encode(random_bytes(32));
    expect(fn () => $this->ai->call('notes.index', ['access_keys' => $bad]))->toThrow(ServiceError::class);

    $lines = array_map(fn (string $line): array => json_decode($line, true), explode("\n", trim((string) file_get_contents($this->home.'/log.jsonl'))));
    expect($lines[0])->toMatchArray(['client' => 'claude-code', 'ok' => false, 'target' => 'project:acme'])
        ->and($lines[1])->toMatchArray(['client' => 'claude-code', 'ok' => false])
        ->and($lines[1])->toHaveKey('access');
});

it('says the token no longer opens a project after its protection changed, so the AI asks again and drops its keys', function (): void {
    $keys = approvedKeys($this, $this->ai);
    $this->ai->call('session.use', ['kind' => 'project', 'slug' => 'acme']);
    $tui = new Unlocker($viewer = $this->svc->client('viewer'));
    $tui->open('project', 'acme');
    $tui->unlock(UnlockCredentials::typed('keyring password'));
    $viewer->call('container.protection', ['kind' => 'project', 'slug' => 'acme', 'protection' => 'none']);
    $viewer->call('container.protection', ['kind' => 'project', 'slug' => 'acme', 'protection' => 'keyring']);
    $viewer->client->disconnect();

    expect(fn () => $this->ai->call('notes.index', ['access_keys' => $keys]))->toThrow(ServiceError::class, 'no longer opens');
});

it('drops its keys in the MCP session when the token no longer opens the project', function (): void {
    $session = new McpSession(app(ServiceDefinition::class));
    $bridge = $this->ai;
    (fn () => $this->service = new class($bridge) extends ServiceClient
    {
        public function __construct(private RecordingCaller $caller) {}

        public function call(string $method, array $params = [], float $timeout = 15.0): array
        {
            return $this->caller->call($method, $params);
        }
    })->call($session);
    $first = $session->requestAccess('acme', '8h', 'read');
    $listed = collect($this->dashboard->call('access.list')['requests'])->firstWhere('code', $first['code']);
    $keyring = app(Keyring::class)->unlock(UnlockCredentials::typed('keyring password'));
    $config = app(ContainerStore::class)->find('acme');
    $seal = base64_encode($this->crypto->seal((string) app(ContainerKeys::class)->masterKey($config, $keyring), base64_decode($listed['public_key'])));
    $keyring->wipe();
    $this->dashboard->call('access.approve', ['id' => $first['code'], 'seals' => [$config->id => $seal]]);
    $session->target = ['kind' => 'project', 'slug' => 'acme', 'via' => 'token'];
    $this->ai->call('session.use', ['kind' => 'project', 'slug' => 'acme']);
    expect($session->accessStatus()['holding_keys_for'])->toBe('acme');

    $tui = new Unlocker($viewer = $this->svc->client('viewer'));
    $tui->open('project', 'acme');
    $tui->unlock(UnlockCredentials::typed('keyring password'));
    $viewer->call('container.protection', ['kind' => 'project', 'slug' => 'acme', 'protection' => 'none']);
    $viewer->call('container.protection', ['kind' => 'project', 'slug' => 'acme', 'protection' => 'keyring']);
    $viewer->client->disconnect();

    expect(fn () => $session->call('notes.index'))->toThrow(ServiceError::class, 'no longer opens')
        ->and($session->accessStatus()['holding_keys_for'])->toBeNull();
});

it('approves a project with its own password without touching the keyring or a security key', function (): void {
    $records = OwnRecords::make('own password');
    $this->cli->call('container.create', ['name' => 'Private', 'kind' => 'project', 'protection' => 'own', 'encryption' => $records['encryption'], 'keypair' => $records['keypair']]);
    $pair = $this->crypto->generateKeypair();
    $request = $this->ai->call('access.request', ['project' => 'private', 'duration' => '1h', 'public_key' => base64_encode($pair['public'])]);

    $data = new DashboardData(new InProcessBackend($this->svc->client('dashboard')));
    $data->tick();
    $tab = new AccessTab($data);
    Keys::type($tab, 'a');
    Keys::press($tab, KeyCode::Tab);
    Keys::type($tab, 'own password');
    $tab->handle(CharKeyEvent::new('s', KeyModifiers::CONTROL));

    expect($this->dashboard->call('access.list')['tokens'])->toHaveCount(1)
        ->and($request['code'])->not->toBe('');
});

it('refuses access approvals to the CLI', function (): void {
    expect($this->cli->client->error('access.list')['code'])->toBe('refused')
        ->and($this->cli->client->error('access.approve', ['id' => 'x'])['code'])->toBe('refused');
});
