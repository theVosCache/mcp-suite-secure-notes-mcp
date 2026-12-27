<?php

declare(strict_types=1);

namespace App\SecureNotes\Server\Methods;

use App\SecureNotes\Actions\Containers\OpenContainer;
use App\SecureNotes\Containers\ContainerSession;
use App\SecureNotes\Data\ContainerConfig;
use App\SecureNotes\Data\Note;
use App\SecureNotes\Enums\ContainerKind;
use App\SecureNotes\Exceptions\NoteConflict;
use App\SecureNotes\Exceptions\NoteRefused;
use App\SecureNotes\Exceptions\SessionLocked;
use App\SecureNotes\Notes\LinkedSpace;
use App\SecureNotes\Notes\NoteDiff;
use App\SecureNotes\Notes\NoteOperations;
use App\SecureNotes\Notes\NoteService;
use App\SecureNotes\Projects\ProjectInfoOperations;
use App\SecureNotes\Server\ServiceState;
use Closure;
use InvalidArgumentException;
use TheVosCache\McpSuite\Service\Server\Call;
use TheVosCache\McpSuite\Service\Server\Handler;
use TheVosCache\McpSuite\Service\Server\ServiceError;

/**
 * The notes, the project info and the review, run in the service on unlocked containers. An `mcp` client works on the
 * project or space its session picked (session.use): with a viewer's code, or by slug for a project it holds an access
 * token for (the viewer code rework); a TUI on the container it opened; the CLI and dashboard name `kind` and `slug`. What an AI writes through a project is
 * unreviewed until the user approves it; every AI write passes the fixed checks.
 */
final readonly class NotesMethods implements Handler
{
    public const string TARGET = 'target';

    /** How an AI session picked its target: `code` (bound to a viewer's code) or `token` (an access token). */
    public const string VIA = 'via';

    /** Service method => the operation (mdvrc's tool name). */
    public const array NOTES = [
        'notes.index' => 'notes_index',
        'notes.list' => 'notes_list',
        'notes.get' => 'notes_get',
        'notes.create' => 'notes_create',
        'notes.update' => 'notes_update',
        'notes.delete' => 'notes_delete',
        'notes.rows.add' => 'notes_rows_add',
        'notes.row.update' => 'notes_row_update',
        'notes.rows.delete' => 'notes_rows_delete',
    ];

    public const array PROJECT_INFO = [
        'project_info.get' => 'project_info',
        'project_info.update' => 'project_info_update',
    ];

    /** The user's side of an AI's project info change (security review F7): only a viewer, the CLI or the dashboard. */
    public const array INFO_REQUESTS = ['project_info.requests', 'project_info.approve', 'project_info.deny'];

    public function __construct(private ServiceState $state) {}

    public function methods(): array
    {
        return ['session.use', ...array_keys(self::NOTES), ...array_keys(self::PROJECT_INFO), ...self::INFO_REQUESTS, 'review.list', 'review.approve', 'review.revert'];
    }

    public function handle(Call $call): array
    {
        return match (true) {
            $call->method === 'session.use' => $this->use($call),
            isset(self::NOTES[$call->method]) => $this->notes($call, self::NOTES[$call->method]),
            isset(self::PROJECT_INFO[$call->method]) => $this->projectInfo($call, self::PROJECT_INFO[$call->method]),
            in_array($call->method, self::INFO_REQUESTS, true) => $this->infoRequests($call),
            $call->method === 'review.list' => $this->review($call, fn (ContainerSession $session, array $spaces): array => $this->unreviewed($session, $spaces)),
            $call->method === 'review.approve' => $this->review($call, fn (ContainerSession $session, array $spaces): array => $this->decide($call, $session, $spaces, true)),
            $call->method === 'review.revert' => $this->review($call, fn (ContainerSession $session, array $spaces): array => $this->decide($call, $session, $spaces, false)),
            default => throw ServiceError::notFound("No method {$call->method}."),
        };
    }

    /**
     * An AI session picks its project or space: with the code its viewer shows (bound while the code lives), or by
     * slug for a project this session holds a valid access token for. With a token for the project a code is not
     * needed: the token is kept (decision 11). Picking again switches.
     *
     * @return array<string, mixed>
     */
    private function use(Call $call): array
    {
        $connection = $call->connection;
        $code = $call->params['code'] ?? null;
        $tokenFirst = false;
        if (is_string($code) && trim($code) !== '') {
            $key = $this->state->codes->targetOf($connection->id, $code, $call->service);
            [$kind, $slug] = explode(':', $key, 2);
            $config = $this->state->find(ContainerKind::from($kind), $slug) ?? throw ServiceError::notFound('That viewer\'s container no longer exists.');
            if ($config->isSpace() || ! $this->state->hasToken($connection->id, $config->id)) {
                $this->state->codes->bind($connection->id, (string) $connection->name, $code, $call->service);
                $via = 'code';
            } else {
                $this->state->codes->unbind($connection->id, null, $call->service);
                $via = 'token';
                $tokenFirst = true;
            }
        } else {
            $config = $this->state->containerOf($call);
            if ($config->isSpace() || ! $this->state->hasToken($connection->id, $config->id)) {
                throw new ServiceError('code_needed', "Picking '{$config->name}' needs the code its viewer shows at the top right (or, for a project, an access token): ask the user for the code.");
            }
            $this->state->codes->unbind($connection->id, null, $call->service);
            $via = 'token';
        }
        $connection->attributes[self::TARGET] = ServiceState::keyOf($config->kind->value, $config->slug);
        $connection->attributes[self::VIA] = $via;

        return [
            'target' => (new ContainerMethods($this->state))->describe($config),
            'spaces' => array_map(fn (LinkedSpace $space): array => [
                'slug' => $space->slug,
                'name' => $space->name,
                'mode' => $space->mode->value,
                'locked' => $space->isLocked(),
            ], $this->linked($config)),
            'via' => $via,
            ...($tokenFirst ? ['token_first' => true] : []),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function notes(Call $call, string $operation): array
    {
        $base = $this->baseOf($call);
        $space = $call->params['space'] ?? null;
        // The linked space the call works on must be unlocked too (and is held while a TUI can unlock it); its link
        // and mode are checked again when the work runs.
        $linked = is_string($space) && trim($space) !== '' && ! $base->isSpace() ? $this->linkedConfig($base, trim($space)) : null;

        return $this->state->whenUnlocked($call, $base, function (ContainerSession $session) use ($call, $operation, $base): array {
            $spaces = $this->linked($base);
            $operations = new NoteOperations;
            $result = $this->translate(fn (): array => $operations->call($operation, $call->params, $session, $spaces, (string) $call->connection->name, $call->connection->kind !== 'mcp'));
            if ($operation === 'notes_index') {
                // The index reads every unlocked linked space: each counts as used (idle lock).
                foreach ($spaces as $linked) {
                    $config = $linked->isLocked() ? null : $this->state->find(ContainerKind::Space, $linked->slug);
                    if ($config instanceof ContainerConfig) {
                        $this->state->touch($config);
                    }
                }
            }
            if ($operations->changes($operation)) {
                $target = $this->targetSlug($call, $base, $spaces);
                $call->service->emit('notes.changed', ['kind' => $target[0], 'slug' => $target[1], 'what' => $call->method]);
                if ($call->connection->kind === 'mcp' && ! $base->isSpace()) {
                    $call->service->emit('review.changed', ['kind' => $base->kind->value, 'slug' => $base->slug]);
                }
            }

            return $result;
        }, $linked);
    }

    /**
     * @return array<string, mixed>
     */
    private function projectInfo(Call $call, string $operation): array
    {
        $base = $this->baseOf($call);
        if ($base->isSpace()) {
            throw ServiceError::invalid("{$call->method} works on a project, not a space.");
        }

        return $this->state->whenUnlocked($call, $base, function (ContainerSession $session) use ($call, $operation, $base): array {
            // A confirmation is bound to this connection (not only the name it reported) and, in the operation, to the project.
            $client = $call->connection->name.'#'.$call->connection->id;
            $result = $this->translate(fn (): array => resolve(ProjectInfoOperations::class)->call($operation, $call->params, $session, $client, $call->connection->kind === 'mcp'));
            if (($result['applied'] ?? false) === true) {
                $call->service->emit('notes.changed', ['kind' => $base->kind->value, 'slug' => $base->slug, 'what' => 'project_info']);
            }
            if (($result['requested'] ?? false) === true) {
                $call->service->emit('info.requested', ['kind' => $base->kind->value, 'slug' => $base->slug]);
            }

            return $result;
        });
    }

    /**
     * The user lists, approves or denies the project info changes AIs asked for.
     *
     * @return array<string, mixed>
     */
    private function infoRequests(Call $call): array
    {
        $base = $this->baseOf($call);
        if ($base->isSpace()) {
            throw ServiceError::invalid("{$call->method} works on a project, not a space.");
        }

        return $this->state->whenUnlocked($call, $base, function (ContainerSession $session) use ($call, $base): array {
            $operations = resolve(ProjectInfoOperations::class);
            $result = $this->translate(fn (): array => match ($call->method) {
                'project_info.requests' => ['requests' => $operations->requests($session)],
                'project_info.approve' => $operations->approve($session, $call->string('id')),
                default => ['denied' => $operations->deny($session, $call->string('id'))],
            });
            if ($call->method !== 'project_info.requests') {
                $call->service->emit('info.requested', ['kind' => $base->kind->value, 'slug' => $base->slug]);
                $call->service->emit('notes.changed', ['kind' => $base->kind->value, 'slug' => $base->slug, 'what' => 'project_info']);
            }

            return $result;
        });
    }

    /**
     * @param  Closure(ContainerSession, list<LinkedSpace>): array<string, mixed>  $work
     * @return array<string, mixed>
     */
    private function review(Call $call, Closure $work): array
    {
        $base = $this->baseOf($call);

        return $this->state->whenUnlocked($call, $base, fn (ContainerSession $session): array => $this->translate(fn (): array => $work($session, $this->linked($base))));
    }

    /**
     * The notes waiting for review in a project and its unlocked linked spaces.
     *
     * @param  list<LinkedSpace>  $spaces
     * @return array<string, mixed>
     */
    private function unreviewed(ContainerSession $session, array $spaces): array
    {
        $describe = fn (Note $note, ?string $space): array => [
            'id' => $note->id,
            'space' => $space,
            'path' => $note->path(),
            'review' => $note->review?->toArray(),
            'version' => $note->version(),
            'diff' => (new NoteDiff)->lines($note->review?->previous === null ? null : Note::fromArray($note->id, $note->review->previous), $note),
        ];
        $notes = array_map(fn (Note $note): array => $describe($note, null), (new NoteService($session))->unreviewed());
        foreach ($spaces as $space) {
            if ($space->session instanceof ContainerSession && ! $space->isLocked()) {
                foreach ((new NoteService($space->session))->unreviewed() as $note) {
                    $notes[] = $describe($note, $space->slug);
                }
            }
        }

        return ['notes' => $notes];
    }

    /**
     * @param  list<LinkedSpace>  $spaces
     * @return array<string, mixed>
     */
    private function decide(Call $call, ContainerSession $session, array $spaces, bool $approve): array
    {
        $space = $call->params['space'] ?? null;
        $target = $session;
        if (is_string($space) && $space !== '') {
            $target = null;
            foreach ($spaces as $linked) {
                if ($linked->slug === $space && ! $linked->isLocked()) {
                    if (! $linked->mode->allowsWrite()) {
                        throw ServiceError::refused("This project may only read the space '{$linked->name}': its review is done in the space's own TUI or through a write link.");
                    }
                    $target = $linked->session;
                }
            }
            $target ?? throw ServiceError::invalid("The space '{$space}' is not linked here or is locked.");
        }
        $service = new NoteService($target);
        $note = $service->get($call->string('id')) ?? throw ServiceError::notFound('Note not found.');
        if (! hash_equals($note->version(), $call->string('version'))) {
            throw new ServiceError('conflict', "'{$note->title}' was changed after it was shown. Look at it again first.");
        }
        $approve ? $service->approve($note->id) : $service->revert($note->id);
        $call->service->emit('review.changed', ['kind' => $session->config()->kind->value, 'slug' => $session->config()->slug]);
        $call->service->emit('notes.changed', ['kind' => $target->config()->kind->value, 'slug' => $target->config()->slug, 'what' => $call->method]);

        return [$approve ? 'approved' : 'reverted' => $call->string('id')];
    }

    /**
     * The container a call works on: the session's pick (an AI), the opened container (a TUI), or `kind`/`slug`.
     */
    private function baseOf(Call $call): ContainerConfig
    {
        if ($call->connection->kind === 'mcp') {
            $this->checkBinding($call);
        }
        $key = match ($call->connection->kind) {
            'mcp' => $call->connection->attributes[self::TARGET] ?? null,
            'viewer' => $call->connection->attributes[TuiMethods::OPENED] ?? null,
            default => null,
        };
        throw_if($call->connection->kind === 'mcp' && ! is_string($key), ServiceError::class, 'no_target', 'Pick a project or space first (target_use); ask the user which one when it is not clear.');
        if (! is_string($key)) {
            return $this->state->containerOf($call);
        }
        [$kind, $slug] = explode(':', $key, 2);

        return $this->state->find(ContainerKind::from($kind), $slug)
            ?? throw ServiceError::notFound('The picked project or space no longer exists.');
    }

    /**
     * An AI session picked by code whose code ended is told why once (`code_ended`), and its pick is cleared.
     */
    private function checkBinding(Call $call): void
    {
        $connection = $call->connection;
        if (($connection->attributes[self::VIA] ?? null) !== 'code' || $this->state->codes->bindingOf($connection->id) !== null) {
            return;
        }
        unset($connection->attributes[self::TARGET], $connection->attributes[self::VIA]);
        $reason = $this->state->codes->takeEnded($connection->id) ?? 'exited';
        $message = match ($reason) {
            'locked' => 'The viewer was locked, so its code ended: ask the user to unlock it and give you the new code.',
            'renewed' => 'The user made a new code in the viewer: ask the user for the new code.',
            'dropped' => 'The user dropped this session from the viewer: ask the user for the code if you should go on.',
            'stopped' => 'The service restarted, so the code ended: ask the user to unlock the viewer and give you the new code.',
            default => 'The viewer was closed, so its code ended: ask the user to open it and give you its code.',
        };

        throw new ServiceError('code_ended', $message, ['reason' => $reason]);
    }

    /**
     * The space linked to a project by slug or name, or null when there is none (the operation then says so).
     */
    private function linkedConfig(ContainerConfig $project, string $nameOrSlug): ?ContainerConfig
    {
        foreach ($this->state->store()->spaces() as $space) {
            if ($space->linkFor($project->id) !== null && ($space->slug === $nameOrSlug || strcasecmp($space->name, $nameOrSlug) === 0)) {
                return $space;
            }
        }

        return null;
    }

    /**
     * A project's linked spaces with the link's mode now and their session when unlocked.
     *
     * @return list<LinkedSpace>
     */
    private function linked(ContainerConfig $config): array
    {
        if ($config->isSpace()) {
            return [];
        }
        $spaces = [];
        foreach ($this->state->store()->spaces() as $space) {
            $link = $space->linkFor($config->id);
            if ($link === null) {
                continue;
            }
            $session = $this->state->sessionOf($space) ?? ($space->isEncrypted() ? null : resolve(OpenContainer::class)->execute($space));
            $spaces[] = new LinkedSpace($space->slug, $space->name, $link->mode, $session);
        }

        return $spaces;
    }

    /**
     * @param  list<LinkedSpace>  $spaces
     * @return array{0: string, 1: string}
     */
    private function targetSlug(Call $call, ContainerConfig $base, array $spaces): array
    {
        $space = $call->params['space'] ?? null;
        foreach ($spaces as $linked) {
            if (is_string($space) && ($linked->slug === trim($space) || strcasecmp($linked->name, trim($space)) === 0)) {
                return ['space', $linked->slug];
            }
        }

        return [$base->kind->value, $base->slug];
    }

    /**
     * Runs an operation and turns its exceptions into the API's errors.
     *
     * @param  Closure(): array<string, mixed>  $work
     * @return array<string, mixed>
     */
    private function translate(Closure $work): array
    {
        try {
            return $work();
        } catch (NoteRefused $refused) {
            throw new ServiceError('check', $refused->getMessage());
        } catch (NoteConflict $conflict) {
            throw new ServiceError('conflict', $conflict->getMessage());
        } catch (SessionLocked $locked) {
            throw new ServiceError('locked', $locked->getMessage());
        } catch (InvalidArgumentException $problem) {
            throw ServiceError::invalid($problem->getMessage());
        }
    }
}
