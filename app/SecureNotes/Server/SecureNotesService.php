<?php

declare(strict_types=1);

namespace App\SecureNotes\Server;

use App\SecureNotes\Data\KeyringConfig;
use App\SecureNotes\Enums\ContainerKind;
use App\SecureNotes\SecureNotes;
use App\SecureNotes\Server\Methods\AccessMethods;
use App\SecureNotes\Server\Methods\ContainerMethods;
use App\SecureNotes\Server\Methods\KeyringMethods;
use App\SecureNotes\Server\Methods\NotesMethods;
use App\SecureNotes\Server\Methods\TemplateMethods;
use App\SecureNotes\Server\Methods\TuiMethods;
use RuntimeException;
use TheVosCache\McpSuite\Common\Support\AtomicFile;
use TheVosCache\McpSuite\Service\Client\ServiceClient;
use TheVosCache\McpSuite\Service\Server\Connection;
use TheVosCache\McpSuite\Service\Server\Service;
use TheVosCache\McpSuite\Service\Server\ServiceDefinition;
use Throwable;

/**
 * securenotes's service on the shared service package: the socket in the home, API version 3, the client kinds of
 * service_api_v3.md and the methods each may call. It starts locked with a new run key, locks idle containers, and
 * wipes every key before it exits.
 */
final class SecureNotesService extends ServiceDefinition
{
    public const int API = 3;

    /** What a Unix socket path may hold (macOS: 104 bytes with the end), as the service package checks. */
    public const int MAX_SOCKET_PATH = 100;

    /** What an AI's MCP server may call: never keyring, container changes, unlock, lock or the review. */
    public const array MCP = [
        'container.list', 'container.check', 'session.use',
        'notes.index', 'notes.list', 'notes.get', 'notes.create', 'notes.update', 'notes.delete',
        'notes.rows.add', 'notes.row.update', 'notes.rows.delete',
        'project_info.get', 'project_info.update',
        'access.request', 'access.status', 'access.token',
    ];

    /** What a container TUI may call. */
    public const array VIEWER = [
        'container.list', 'container.check', 'keyring.get', 'keyring.verified',
        'tui.open', 'unlock', 'lock', 'tui.activity', 'tui.code.renew', 'tui.ai.list', 'tui.ai.drop', 'tui.calls',
        'container.records.replace', 'container.protection',
        'container.rename', 'container.template', 'container.link', 'container.unlink', 'container.link.mode', 'template.list',
        'notes.index', 'notes.list', 'notes.get', 'notes.create', 'notes.update', 'notes.delete',
        'notes.rows.add', 'notes.row.update', 'notes.rows.delete',
        'project_info.get', 'project_info.update', 'project_info.requests', 'project_info.approve', 'project_info.deny',
        'review.list', 'review.approve', 'review.revert',
    ];

    /** Access approvals: only in the dashboard. */
    public const array DASHBOARD_ONLY = ['access.list', 'access.approve', 'access.deny', 'access.revoke'];

    /** What only a TUI (or an AI session, session.use) does: never the CLI or the dashboard. */
    public const array TUI_ONLY = ['tui.open', 'unlock', 'tui.activity', 'tui.code.renew', 'tui.ai.list', 'tui.ai.drop', 'tui.calls', 'session.use', 'access.request', 'access.status', 'access.token'];

    public function __construct(private readonly ServiceState $state, private readonly string $version) {}

    public function name(): string
    {
        return SecureNotes::NAME;
    }

    public function socketPath(): string
    {
        return $this->state->home.'/run/securenotes.sock';
    }

    public function apiVersion(): int
    {
        return self::API;
    }

    public function version(): string
    {
        return $this->version;
    }

    public function clientKinds(): array
    {
        $manage = array_values(array_diff($this->allMethods(), self::TUI_ONLY));

        return [
            // Approving access is for the dashboard's Access tab only (SECURITY.md 8a).
            'cli' => array_values(array_diff($manage, self::DASHBOARD_ONLY)),
            'dashboard' => $manage,
            'viewer' => [...self::VIEWER, 'status', 'subscribe', 'unsubscribe'],
            'mcp' => [...self::MCP, 'status', 'subscribe', 'unsubscribe'],
        ];
    }

    /**
     * @return list<string>
     */
    private function allMethods(): array
    {
        $methods = ['status', 'subscribe', 'unsubscribe', 'service.stop'];
        foreach ($this->handlers() as $handler) {
            $methods = [...$methods, ...$handler->methods()];
        }

        return $methods;
    }

    public function handlers(): array
    {
        return [
            new KeyringMethods($this->state),
            new ContainerMethods($this->state),
            new TuiMethods($this->state),
            new NotesMethods($this->state),
            new TemplateMethods($this->state),
            new AccessMethods($this->state),
        ];
    }

    public function errorCodes(): array
    {
        return ['locked', 'conflict', 'check', 'no_target', 'code_needed', 'code_invalid', 'code_limited', 'code_ended', 'keyring_unverified'];
    }

    public function status(Service $service): array
    {
        $keyring = KeyringMethods::current()['keyring'];
        $containers = [];
        foreach ([ContainerKind::Project, ContainerKind::Space] as $kind) {
            foreach ($this->state->store()->all($kind) as $config) {
                $containers[] = (new ContainerMethods($this->state))->describe($config);
            }
        }

        return [
            'home' => $this->state->home,
            'keyring' => $keyring === null ? null : ['policy' => $this->policyOf($keyring), 'checked' => $this->state->keyringChecked()],
            'containers' => $containers,
            'codes' => $this->state->codes->summary(),
            'idle_lock_seconds' => $this->state->idleSeconds,
            'problems' => $this->state->problems,
        ];
    }

    /**
     * @param  array<string, mixed>  $keyring
     */
    private function policyOf(array $keyring): string
    {
        try {
            return KeyringMethods::policy(KeyringConfig::fromArray($keyring));
        } catch (Throwable) {
            return 'unreadable';
        }
    }

    public function boot(Service $service): void
    {
        AtomicFile::ensureDirectory($this->state->home);
        $this->state->runKey();
        $this->state->log->write('service started (pid '.getmypid().", version {$this->version}); everything is locked.");

        $service->timers()->every(15.0, function () use ($service): void {
            $this->state->lockIdle($service);
        });
    }

    /**
     * Before it exits: every master key, every viewer code and the run key are wiped.
     */
    public function stopping(Service $service): void
    {
        $this->state->shutdown($service);
        $this->state->log->write('service stopped; every key was wiped.');
    }

    public function disconnected(Connection $connection, Service $service): void
    {
        (new TuiMethods($this->state))->gone($connection, $service);
        $this->state->codes->forget($connection->id, $service);
        $this->state->forgetAccessOf($connection->id);
    }

    public function client(array $identity, bool $autostart = true): ServiceClient
    {
        if (strlen($this->socketPath()) > self::MAX_SOCKET_PATH) {
            throw new RuntimeException("The socket path is too long for a Unix socket ({$this->socketPath()}): set SECURENOTES_HOME to a shorter folder.");
        }

        return parent::client($identity, $autostart);
    }

    public function serveCommand(): array
    {
        return [...SecureNotes::command(), 'serve:start'];
    }

    public function serviceEnvironment(): array
    {
        return ['SECURENOTES_HOME' => $this->state->home];
    }

    public function logPath(): string
    {
        return $this->state->home.'/log/service.log';
    }
}
