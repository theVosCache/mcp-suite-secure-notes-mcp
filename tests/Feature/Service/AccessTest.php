<?php

declare(strict_types=1);

use App\Client\KeyringEditor;
use App\Containers\ContainerKeys;
use App\Containers\ContainerStore;
use App\Crypto\CryptoService;
use App\Enums\ContainerKind;
use App\Keyring\Keyring;
use App\Unlock\UnlockCredentials;
use Tests\Support\InProcess;
use Tests\Support\RecordingCaller;
use TheVosCache\McpSuite\Service\Server\ServiceError;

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

    expect(fn () => $this->ai->call('notes.index'))->toThrow(ServiceError::class, 'locked');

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
    $other = $this->svc->client('mcp', 'claude-code');
    $other->call('session.use', ['kind' => 'project', 'slug' => 'acme']);

    expect(fn () => $other->call('notes.index', ['access_keys' => $keys]))->toThrow(ServiceError::class, 'access token');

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
