<?php

declare(strict_types=1);

namespace App\SecureNotes\Server\Methods;

use App\SecureNotes\Data\ContainerConfig;
use App\SecureNotes\Enums\ContainerKind;
use App\SecureNotes\Server\Access\AccessCode;
use App\SecureNotes\Server\Access\AccessDuration;
use App\SecureNotes\Server\Access\AccessRequest;
use App\SecureNotes\Server\Access\AccessToken;
use App\SecureNotes\Server\ServiceState;
use Illuminate\Support\Str;
use InvalidArgumentException;
use TheVosCache\McpSuite\Service\Server\Call;
use TheVosCache\McpSuite\Service\Server\Handler;
use TheVosCache\McpSuite\Service\Server\ServiceError;

/**
 * Access tokens on mdvrc's model (decision 9). An AI asks (access.request, only when the user told it to) with the
 * public half of a key pair its MCP process made; the user approves the code in the dashboard, which seals the master
 * keys to that public key; the MCP process fetches the seals once (access.token), opens them, and sends the keys with
 * each call for that project. The service checks the token on every call and uses the keys for that call only.
 */
final readonly class AccessMethods implements Handler
{
    public function __construct(private ServiceState $state) {}

    public function methods(): array
    {
        return ['access.request', 'access.status', 'access.token', 'access.list', 'access.approve', 'access.deny', 'access.revoke'];
    }

    public function handle(Call $call): array
    {
        $this->state->forgetExpired();

        return match ($call->method) {
            'access.request' => $this->request($call),
            'access.status' => $this->status($call),
            'access.token' => $this->token($call),
            'access.list' => $this->list(),
            'access.approve' => $this->approve($call),
            'access.deny' => $this->deny($call),
            'access.revoke' => $this->revoke($call),
            default => throw ServiceError::notFound("No method {$call->method}."),
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function request(Call $call): array
    {
        $project = $this->state->find(ContainerKind::Project, $call->string('project'))
            ?? throw ServiceError::notFound("There is no project '{$call->string('project')}'.");
        if (! $project->isEncrypted()) {
            throw ServiceError::invalid("'{$project->name}' has no password: it needs no access token.");
        }
        try {
            $duration = AccessDuration::parse($call->string('duration'));
        } catch (InvalidArgumentException $problem) {
            throw ServiceError::invalid($problem->getMessage());
        }
        $public = base64_decode($call->string('public_key'), true);
        if ($public === false || strlen($public) !== SODIUM_CRYPTO_BOX_PUBLICKEYBYTES) {
            throw ServiceError::invalid("'public_key' must be the public half of an X25519 key pair, base64-encoded.");
        }
        foreach ($this->state->requests as $existing) {
            if ($existing->connection === $call->connection->id) {
                throw ServiceError::refused("This session already waits for an approval (code {$existing->code}).");
            }
        }
        $request = new AccessRequest(
            (string) Str::uuid(),
            AccessCode::generate(),
            $call->connection->id,
            (string) $call->connection->name,
            $project->id,
            $project->slug,
            $duration,
            mb_substr(trim((string) ($call->params['reason'] ?? '')), 0, 300),
            $public,
            ($this->state->now)(),
        );
        $this->state->requests[$request->id] = $request;
        $call->service->emit('access.requested', ['code' => $request->code, 'project' => $project->slug]);
        $this->state->log->write("access requested for project {$project->slug} by an mcp client ({$request->code}).");

        return ['code' => $request->code, 'project' => $project->slug, 'duration' => $duration->label(), 'expires_in_seconds' => AccessRequest::LIFETIME];
    }

    /**
     * @return array<string, mixed>
     */
    private function status(Call $call): array
    {
        $requests = array_values(array_filter($this->state->requests, fn (AccessRequest $request): bool => $request->connection === $call->connection->id));
        $tokens = array_values(array_filter($this->state->tokens, fn (AccessToken $token): bool => $token->connection === $call->connection->id));

        return [
            'waiting' => array_map(fn (AccessRequest $request): array => ['code' => $request->code, 'project' => $request->project], $requests),
            'tokens' => array_map(fn (AccessToken $token): array => ['project' => $token->project, 'until' => gmdate('Y-m-d\TH:i:s\Z', $token->expiresAt)], $tokens),
        ];
    }

    /**
     * The seals of this connection's approved token, once: the service forgets them after handing them out.
     *
     * @return array<string, mixed>
     */
    private function token(Call $call): array
    {
        foreach ($this->state->tokens as $token) {
            if ($token->connection === $call->connection->id && $token->seals !== []) {
                $seals = $token->seals;
                $token->seals = [];

                return ['project' => $token->project, 'until' => gmdate('Y-m-d\TH:i:s\Z', $token->expiresAt), 'seals' => $seals];
            }
        }

        $waiting = array_filter($this->state->requests, fn (AccessRequest $request): bool => $request->connection === $call->connection->id) !== [];

        return ['seals' => [], 'waiting' => $waiting];
    }

    /**
     * @return array<string, mixed>
     */
    private function list(): array
    {
        return [
            'requests' => array_values(array_map(function (AccessRequest $request): array {
                $project = $this->state->find(ContainerKind::Project, $request->project);

                return [
                    ...$request->describe(),
                    'project_config' => $project?->toArray(),
                    'spaces' => $project instanceof ContainerConfig ? array_map(fn (ContainerConfig $space): array => $space->toArray(), $this->linked($project)) : [],
                ];
            }, $this->state->requests)),
            'tokens' => array_values(array_map(fn (AccessToken $token): array => $token->describe(), $this->state->tokens)),
        ];
    }

    /**
     * The dashboard approves: it sends the master keys sealed to the request's public key (the project's, and the
     * linked spaces it could open). The service checks each seal belongs to the project or a space linked to it.
     *
     * @return array<string, mixed>
     */
    private function approve(Call $call): array
    {
        $request = $this->requestOf($call);
        $project = $this->state->find(ContainerKind::Project, $request->project) ?? throw ServiceError::notFound('The project no longer exists.');
        $seals = $call->params['seals'] ?? null;
        if (! is_array($seals) || ! isset($seals[$project->id]) || ! is_string($seals[$project->id])) {
            throw ServiceError::invalid("'seals' must hold at least the project's master key sealed to the request's key.");
        }
        $allowed = [$project->id => $project->vaultGeneration];
        foreach ($this->linked($project) as $space) {
            $allowed[$space->id] = $space->vaultGeneration;
        }
        $kept = [];
        $generations = [];
        foreach ($seals as $id => $seal) {
            if (! isset($allowed[(string) $id]) || ! is_string($seal)) {
                throw ServiceError::refused('A seal for a container that is not this project or linked to it.');
            }
            $kept[(string) $id] = $seal;
            $generations[(string) $id] = $allowed[(string) $id];
        }
        unset($this->state->requests[$request->id]);
        $token = new AccessToken((string) Str::uuid(), $request->connection, $request->client, $project->id, $project->slug, ($this->state->now)() + $request->duration->seconds, $kept, array_keys($kept), $generations);
        $this->state->tokens[$token->id] = $token;
        $call->service->emit('access.changed', ['what' => 'approved', 'project' => $project->slug]);
        $this->state->log->write("access approved for project {$project->slug} ({$request->code}) for {$request->duration->label()}.");

        return ['approved' => true, 'token' => $token->describe()];
    }

    /**
     * @return array<string, mixed>
     */
    private function deny(Call $call): array
    {
        $request = $this->requestOf($call);
        unset($this->state->requests[$request->id]);
        $call->service->emit('access.changed', ['what' => 'denied', 'project' => $request->project]);

        return ['denied' => true];
    }

    /**
     * @return array<string, mixed>
     */
    private function revoke(Call $call): array
    {
        $token = $this->state->tokens[$call->string('id')] ?? throw ServiceError::notFound('There is no such access token.');
        unset($this->state->tokens[$token->id]);
        $call->service->emit('access.changed', ['what' => 'revoked', 'project' => $token->project]);
        $this->state->log->write("access token for project {$token->project} revoked.");

        return ['revoked' => true];
    }

    private function requestOf(Call $call): AccessRequest
    {
        $wanted = $call->string('id');
        foreach ($this->state->requests as $request) {
            if ($request->id === $wanted || $request->code === strtoupper($wanted)) {
                return $request;
            }
        }

        throw ServiceError::notFound('There is no such access request (it may have expired after 15 minutes).');
    }

    /**
     * @return list<ContainerConfig>
     */
    private function linked(ContainerConfig $project): array
    {
        return array_values(array_filter($this->state->store()->spaces(), fn (ContainerConfig $space): bool => $space->linkFor($project->id) !== null));
    }
}
