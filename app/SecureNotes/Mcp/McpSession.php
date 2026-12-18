<?php

declare(strict_types=1);

namespace App\SecureNotes\Mcp;

use App\SecureNotes\Crypto\CryptoService;
use RuntimeException;
use TheVosCache\McpSuite\Service\Client\ServiceClient;
use TheVosCache\McpSuite\Service\Server\ServiceDefinition;
use TheVosCache\McpSuite\Service\Server\ServiceError;
use Throwable;

/**
 * The state of one `securenotes mcp` process, which is one AI session: the client's name, the project or space the
 * session picked (none until target_use), and its connection to the service (started when it is not running). After
 * the service restarts, the pick is sent again on the new connection.
 *
 * With an approved access token (decision 9) it also holds that token's master keys, in memory only, and sends them
 * with each notes and project info call for that project; it wipes them when the token ends or the process exits.
 */
final class McpSession
{
    /** @var array{kind: string, slug: string, via: string}|null how this session picked (never the code) */
    public ?array $target = null;

    public string $client = 'an AI';

    /** Set when the session's tool list changed; the server tells the client after its answer. */
    public bool $listChanged = false;

    /** Set when the service restarted under a pick by code: the next notes call says the code ended (`stopped`). */
    private bool $endedByRestart = false;

    /**
     * Once after the service restarted under a pick by code: why the session has no pick any more. Null otherwise.
     */
    public function takeRestartNotice(): ?string
    {
        if (! $this->endedByRestart) {
            return null;
        }
        $this->endedByRestart = false;

        return 'The securenotes service restarted, so the viewer\'s code ended: ask the user to unlock the viewer and give you the new code.';
    }

    /**
     * A new pick: what happened to an earlier one no longer needs saying.
     *
     * @param  array{kind: string, slug: string, via: string}  $target
     */
    public function picked(array $target): void
    {
        $this->target = $target;
        $this->endedByRestart = false;
    }

    private ?ServiceClient $service = null;

    /** The key pair of a request waiting for the user's approval: the secret half never leaves this process. */
    private ?string $requestSecret = null;

    private ?string $requestPublic = null;

    /** @var array<string, string|null> the token's master keys by container id (null once wiped) */
    private array $keys = [];

    private ?string $tokenProject = null;

    private int $tokenUntil = 0;

    public function __construct(private readonly ServiceDefinition $definition, private readonly CryptoService $crypto = new CryptoService) {}

    /**
     * Ask for access to a project: a new key pair, its public half to the service. Only when the user said so (the
     * tool says it; the service cannot check it, the user's approval in the dashboard is the gate).
     *
     * @return array<string, mixed> the service's answer: the code to show the user
     */
    public function requestAccess(string $project, string $duration, string $reason): array
    {
        $pair = $this->crypto->generateKeypair();
        $secret = $pair['secret'];
        try {
            $answer = $this->call('access.request', ['project' => $project, 'duration' => $duration, 'reason' => $reason, 'public_key' => base64_encode($pair['public'])]);
        } catch (Throwable $refused) {
            // Refused (another request waits, a bad duration): the waiting request keeps its own key pair.
            $this->crypto->wipe($secret);

            throw $refused;
        }
        $this->forgetRequest();
        $this->requestSecret = $secret;
        $this->requestPublic = $pair['public'];

        return $answer;
    }

    /**
     * @return array<string, mixed>
     */
    public function accessStatus(): array
    {
        $this->collectToken();
        $status = $this->call('access.status');
        if (($status['waiting'] ?? []) === []) {
            // Denied, expired or gone with a service restart: the request's key pair is not needed any more.
            $this->forgetRequest();
        }

        return [...$status, 'holding_keys_for' => $this->keys === [] ? null : $this->tokenProject];
    }

    public function __destruct()
    {
        $this->forgetKeys();
        $this->forgetRequest();
    }

    /**
     * Calls the service as an `mcp` client. A call on a locked container is answered at once.
     *
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     *
     * @throws RuntimeException when the service cannot be reached
     */
    public function call(string $method, array $params = []): array
    {
        if (! $this->service instanceof ServiceClient) {
            $this->service = $this->definition->client(['client' => 'mcp', 'name' => $this->client]);
            $this->service->onReconnect(function (ServiceClient $client): void {
                // A pick by code ended with the old service run (its codes went with it): the next call says so once.
                // A token pick is sent again.
                if ($this->target !== null && $this->target['via'] === 'token') {
                    $client->call('session.use', ['kind' => $this->target['kind'], 'slug' => $this->target['slug']]);
                } elseif ($this->target !== null) {
                    $this->target = null;
                    $this->listChanged = true;
                    $this->endedByRestart = true;
                }
            });
        }

        if ($this->usesKeys($method)) {
            $this->collectToken();
            if ($this->keys !== [] && $this->tokenUntil <= time()) {
                $this->forgetKeys();
            }
            if ($this->keys !== [] && $this->target !== null && $this->target['via'] === 'token' && $this->target['kind'] === 'project' && $this->target['slug'] === $this->tokenProject) {
                $params['access_keys'] = array_map(fn (?string $key): string => base64_encode((string) $key), array_filter($this->keys, is_string(...)));
            }
        }

        try {
            return $this->service->call($method, $params, 75.0);
        } catch (ServiceError $error) {
            if ($error->errorCode === 'no_target' && ($notice = $this->takeRestartNotice()) !== null) {
                throw new ServiceError('code_ended', $notice, ['reason' => 'stopped']);
            }
            if ($error->errorCode === 'code_ended') {
                // The pick is gone in the service; the notes tools are no longer listed.
                $this->target = null;
                $this->listChanged = true;
            }
            if (isset($params['access_keys']) && $error->errorCode === 'refused' && str_contains($error->getMessage(), 'access token')) {
                $this->forgetKeys();
            }

            throw $error;
        }
    }

    private function usesKeys(string $method): bool
    {
        return str_starts_with($method, 'notes.') || str_starts_with($method, 'project_info.');
    }

    /**
     * Once the user approved the request: fetch the seals (the service hands them out once), open them with the
     * request's secret key, keep the master keys, and wipe the secret key.
     */
    private function collectToken(): void
    {
        if ($this->requestSecret === null || $this->requestPublic === null || ! $this->service instanceof ServiceClient) {
            return;
        }
        $answer = $this->service->call('access.token');
        if (($answer['seals'] ?? []) === []) {
            if (($answer['waiting'] ?? true) === false) {
                $this->forgetRequest();
            }

            return;
        }
        $this->forgetKeys();
        foreach ($answer['seals'] as $id => $seal) {
            $sealed = base64_decode((string) $seal, true);
            $key = $sealed === false ? null : $this->crypto->unseal($sealed, $this->requestPublic, $this->requestSecret);
            if ($key !== null) {
                $this->keys[(string) $id] = $key;
            }
        }
        $this->tokenProject = (string) $answer['project'];
        $this->tokenUntil = (int) strtotime((string) $answer['until']);
        $this->forgetRequest();
    }

    private function forgetKeys(): void
    {
        foreach (array_keys($this->keys) as $id) {
            $this->crypto->wipe($this->keys[$id]);
        }
        $this->keys = [];
        $this->tokenProject = null;
        $this->tokenUntil = 0;
    }

    private function forgetRequest(): void
    {
        $this->crypto->wipe($this->requestSecret);
        $this->requestSecret = null;
        $this->requestPublic = null;
    }
}
