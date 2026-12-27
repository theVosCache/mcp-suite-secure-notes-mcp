<?php

declare(strict_types=1);

namespace App\SecureNotes\Server\Methods;

use App\SecureNotes\Actions\Containers\ApplyTemplate;
use App\SecureNotes\Actions\Containers\DeleteContainer;
use App\SecureNotes\Actions\Containers\OpenContainer;
use App\SecureNotes\Actions\Containers\RenameContainer;
use App\SecureNotes\Actions\Spaces\LinkSpace;
use App\SecureNotes\Actions\Spaces\SetLinkMode;
use App\SecureNotes\Actions\Spaces\UnlinkSpace;
use App\SecureNotes\Containers\ContainerActivity;
use App\SecureNotes\Containers\ContainerSession;
use App\SecureNotes\Containers\Keypairs;
use App\SecureNotes\Crypto\Handover\SealedHandover;
use App\SecureNotes\Crypto\Vault\VaultMigrator;
use App\SecureNotes\Data\ContainerConfig;
use App\SecureNotes\Data\EncryptionConfig;
use App\SecureNotes\Data\Keypair;
use App\SecureNotes\Data\ProjectTemplate;
use App\SecureNotes\Enums\ContainerKind;
use App\SecureNotes\Enums\LinkMode;
use App\SecureNotes\Enums\Protection;
use App\SecureNotes\Enums\UnlockMethodType;
use App\SecureNotes\Exceptions\DecryptionFailed;
use App\SecureNotes\Exceptions\KeyringUnavailable;
use App\SecureNotes\Server\Access\AccessToken;
use App\SecureNotes\Server\HeldContainer;
use App\SecureNotes\Server\ServiceState;
use App\SecureNotes\Templates\TemplateStore;
use InvalidArgumentException;
use TheVosCache\McpSuite\Service\Server\Call;
use TheVosCache\McpSuite\Service\Server\Handler;
use TheVosCache\McpSuite\Service\Server\ServiceError;
use Throwable;

/**
 * Projects and spaces: list, create, rename, delete, links, an own container's records, and protection changes. A
 * container with its own password is made, and its records changed, in the client (the password stays there); the
 * service gets the records and stores them. container.check runs on an unlocked container; it never waits.
 */
final readonly class ContainerMethods implements Handler
{
    public function __construct(private ServiceState $state) {}

    public function methods(): array
    {
        return [
            'container.list', 'container.create', 'container.rename', 'container.delete',
            'container.link', 'container.unlink', 'container.link.mode',
            'container.records.replace', 'container.protection', 'container.template', 'container.check',
        ];
    }

    /** What a viewer may change, of the container it has open: its own records and protection. */
    private const array OWN = ['container.records.replace', 'container.protection'];

    /** And of the project it has open: its name, template and links (its Settings tab). */
    private const array OWN_PROJECT = ['container.rename', 'container.template', 'container.link', 'container.unlink', 'container.link.mode'];

    public function handle(Call $call): array
    {
        $this->onlyOwn($call);
        try {
            return match ($call->method) {
                'container.list' => ['containers' => $this->list($call)],
                'container.create' => $this->create($call),
                'container.rename' => $this->rename($call),
                'container.delete' => $this->delete($call),
                'container.link' => $this->link($call),
                'container.unlink' => $this->unlink($call),
                'container.link.mode' => $this->linkMode($call),
                'container.records.replace' => $this->replaceRecords($call),
                'container.protection' => $this->protection($call),
                'container.template' => $this->template($call),
                'container.check' => $this->check($call),
                default => throw ServiceError::notFound("No method {$call->method}."),
            };
        } catch (InvalidArgumentException $problem) {
            throw ServiceError::invalid($problem->getMessage());
        } catch (KeyringUnavailable $problem) {
            throw ServiceError::refused($problem->getMessage());
        }
    }

    /**
     * Every project and space as clients see them: plain configs only, never a key. An AI also sees whether each
     * viewer is open and unlocked (so it can ask for its code) and whether it holds a token for it; the user's own clients
     * see how many items it has and when it last changed.
     *
     * @return list<array<string, mixed>>
     */
    public function list(?Call $call = null): array
    {
        $store = $this->state->store();
        $projects = $store->all();
        $byId = [];
        foreach ($projects as $project) {
            $byId[$project->id] = $project->slug;
        }
        $spaces = $store->spaces();
        $containers = [];
        foreach ($projects as $project) {
            $linked = [];
            foreach ($spaces as $space) {
                $link = $space->linkFor($project->id);
                if ($link !== null) {
                    $linked[] = ['space' => $space->slug, 'mode' => $link->mode->value];
                }
            }
            $containers[] = [...$this->describe($project), 'linked' => $linked, ...$this->forClient($call, $project)];
        }
        foreach ($spaces as $space) {
            $links = [];
            foreach ($space->links as $link) {
                if (isset($byId[$link->projectId])) {
                    $links[] = ['project' => $byId[$link->projectId], 'mode' => $link->mode->value];
                }
            }
            $containers[] = [...$this->describe($space), 'links' => $links, ...$this->forClient($call, $space)];
        }

        return $containers;
    }

    /**
     * @return array<string, bool|int|string|null>
     */
    private function forClient(?Call $call, ContainerConfig $config): array
    {
        if (! $call instanceof Call || $call->connection->kind !== 'mcp') {
            return resolve(ContainerActivity::class)->of($config);
        }

        return [
            'viewer_unlocked' => $this->state->tuiOf($config) !== null && ! $this->state->isLocked($config),
            'token' => ! $config->isSpace() && $this->state->hasToken($call->connection->id, $config->id),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function describe(ContainerConfig $config): array
    {
        return [
            'kind' => $config->kind->value,
            'slug' => $config->slug,
            'name' => $config->name,
            'protection' => $config->protection->value,
            'locked' => $this->state->isLocked($config),
            'tui' => $this->state->tuiOf($config) !== null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function create(Call $call): array
    {
        $kind = ContainerKind::tryFrom($call->string('kind')) ?? throw ServiceError::invalid("'kind' is project or space.");
        $protection = Protection::tryFrom($call->string('protection')) ?? throw ServiceError::invalid("'protection' is none, keyring or own.");
        $made = $protection === Protection::Own ? $this->alreadyMade($call, $kind) : null;
        $template = $call->params['template'] ?? null;
        $found = is_string($template) && $template !== '' && $kind === ContainerKind::Project
            ? resolve(TemplateStore::class)->find($template) ?? throw ServiceError::notFound("There is no template '{$template}'.")
            : null;
        // Sent again: the rest is done once more, as the service may have stopped before it.
        $config = $made ?? $this->store($call, $kind, $protection);
        $applied = null;
        if ($found instanceof ProjectTemplate) {
            $applied = resolve(ApplyTemplate::class)->execute($config, $found);
            $config = $applied['config'];
            $this->state->held($config)?->session->updateConfig($config);
        }
        $this->changed($call, $config, 'created');

        return ['container' => $this->describe($config), 'linked' => $applied['linked'] ?? [], 'missing' => $applied['missing'] ?? []];
    }

    /**
     * Writes a new container with its protection.
     */
    private function store(Call $call, ContainerKind $kind, Protection $protection): ContainerConfig
    {
        $config = $this->state->store()->prepare($call->string('name'), $kind);

        if ($protection === Protection::Keyring) {
            $masterKey = $this->state->crypto->randomKey();
            try {
                $config = $config->withProtection(Protection::Keyring, $this->state->sealToCheckedKeyring($masterKey), null, resolve(Keypairs::class)->generate($masterKey));
            } finally {
                $this->state->crypto->wipe($masterKey);
            }
        }
        if ($protection === Protection::Own) {
            $config = $config->withProtection(Protection::Own, null, $this->encryptionFrom($call), $this->keypairFrom($call));
        }

        $this->state->store()->create($config);

        return $config;
    }

    /**
     * The container an earlier send of this same call made, when its answer got lost: its unlock records, which are
     * random, are the ones sent now.
     */
    private function alreadyMade(Call $call, ContainerKind $kind): ?ContainerConfig
    {
        $existing = $this->state->store()->resolve($call->string('name'), $kind);

        return $existing?->protection === Protection::Own && $existing->ownEncryption()->toArray() === $this->encryptionFrom($call)->toArray() ? $existing : null;
    }

    /**
     * @return array<string, mixed>
     */
    private function rename(Call $call): array
    {
        $config = resolve(RenameContainer::class)->execute($this->state->containerOf($call), $call->string('name'));
        $this->state->held($config)?->session->updateConfig($config);
        $this->changed($call, $config, 'renamed');

        return ['container' => $this->describe($config)];
    }

    /**
     * Gives a project another template, or none (`template` null). Only the template: the spaces it names are not
     * linked, and what the project info holds stays (a field the new template lacks stays while it is filled in).
     *
     * @return array<string, mixed>
     */
    private function template(Call $call): array
    {
        $project = $this->state->find(ContainerKind::Project, $call->string('slug')) ?? throw ServiceError::notFound("There is no project '{$call->string('slug')}'.");
        $slug = $call->params['template'] ?? null;
        if ($slug !== null && (! is_string($slug) || ! resolve(TemplateStore::class)->find($slug) instanceof ProjectTemplate)) {
            throw ServiceError::notFound('There is no such template.');
        }
        $updated = $project->withTemplate($slug);
        $this->state->store()->save($updated);
        $this->state->held($updated)?->session->updateConfig($updated);
        $this->changed($call, $updated, 'template');

        return ['container' => $this->describe($updated)];
    }

    /**
     * A viewer changes only what it has open: a call for another container is refused.
     */
    private function onlyOwn(Call $call): void
    {
        $project = in_array($call->method, self::OWN_PROJECT, true);
        if ($call->connection->kind !== 'viewer' || (! $project && ! in_array($call->method, self::OWN, true))) {
            return;
        }
        $named = match ($call->method) {
            'container.link', 'container.unlink', 'container.link.mode' => ServiceState::keyOf('project', $call->string('project')),
            'container.template' => ServiceState::keyOf('project', $call->string('slug')),
            default => ServiceState::keyOf($call->string('kind'), $call->string('slug')),
        };
        $opened = $call->connection->attributes[TuiMethods::OPENED] ?? null;
        if ($named !== $opened || ($project && ! str_starts_with($named, 'project:'))) {
            throw ServiceError::refused($project ? 'A viewer changes the name, template and links of the project it has open only.' : 'A viewer changes only what it has open.');
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function delete(Call $call): array
    {
        $config = $this->state->containerOf($call);
        if (($call->params['confirm'] ?? null) !== $config->name) {
            throw ServiceError::invalid("To delete '{$config->name}', send its name in 'confirm'. This cannot be undone.");
        }
        if ($this->state->tuiOf($config) !== null || $this->state->held($config) instanceof HeldContainer) {
            throw ServiceError::refused("'{$config->name}' is open in a TUI: close it first.");
        }
        resolve(DeleteContainer::class)->execute($config);
        $this->changed($call, $config, 'deleted');

        return ['deleted' => true];
    }

    /**
     * @return array<string, mixed>
     */
    private function link(Call $call): array
    {
        [$project, $space] = $this->pair($call);
        $mode = LinkMode::tryFrom((string) ($call->params['mode'] ?? 'read')) ?? throw ServiceError::invalid("'mode' is read or write.");
        $updated = resolve(LinkSpace::class)->execute($project, $space, $mode);
        $this->changed($call, $updated, 'linked');

        return ['container' => $this->describe($updated)];
    }

    /**
     * @return array<string, mixed>
     */
    private function unlink(Call $call): array
    {
        [$project, $space] = $this->pair($call);
        $updated = resolve(UnlinkSpace::class)->execute($project, $space);
        $this->changed($call, $updated, 'unlinked');

        return ['container' => $this->describe($updated)];
    }

    /**
     * @return array<string, mixed>
     */
    private function linkMode(Call $call): array
    {
        [$project, $space] = $this->pair($call);
        $mode = LinkMode::tryFrom($call->string('mode')) ?? throw ServiceError::invalid("'mode' is read or write.");
        $updated = resolve(SetLinkMode::class)->execute($project, $space, $mode);
        $this->changed($call, $updated, 'linked');

        return ['container' => $this->describe($updated)];
    }

    /**
     * An own container's new records (a password or key change made in the client). They must be based on the
     * records as they are now.
     *
     * @return array<string, mixed>
     */
    private function replaceRecords(Call $call): array
    {
        $config = $this->state->containerOf($call);
        if ($config->protection !== Protection::Own) {
            throw ServiceError::invalid("'{$config->name}' has no password of its own: its records are the keyring's.");
        }
        throw_if(($call->params['hash'] ?? null) !== self::recordsHash($config), ServiceError::class, 'conflict', 'The records changed since they were read: read them again and redo the change.');
        $updated = $config->withEncryption($this->encryptionFrom($call));
        $this->state->store()->save($updated);
        $this->state->held($config)?->session->updateConfig($updated);
        $this->changed($call, $updated, 'records');

        return ['replaced' => true, 'hash' => self::recordsHash($updated)];
    }

    public static function recordsHash(ContainerConfig $config): ?string
    {
        return $config->encryption === null ? null : hash('sha256', (string) json_encode($config->encryption->toArray()));
    }

    /**
     * The access tokens to a project hold its old master key, which opens nothing any more: they end here, so no screen
     * shows them as working.
     */
    private function endTokens(ContainerConfig $project, Call $call): int
    {
        $before = count($this->state->tokens);
        $this->state->tokens = array_filter($this->state->tokens, fn (AccessToken $token): bool => $token->projectId !== $project->id);
        $ended = $before - count($this->state->tokens);
        if ($ended > 0) {
            $call->service->emit('access.changed', ['what' => 'ended', 'project' => $project->slug]);
            $this->state->log->write("{$ended} access token(s) for project {$project->slug} ended with its protection change.");
        }

        return $ended;
    }

    /**
     * Move an unlocked (or plain) container to another protection, through a new vault generation under a new master
     * key. To `own` the client makes the records and the new key and sends the key sealed to the run key.
     *
     * @return array<string, mixed>
     */
    private function protection(Call $call): array
    {
        $config = $this->state->containerOf($call);
        $target = Protection::tryFrom($call->string('protection')) ?? throw ServiceError::invalid("'protection' is none, keyring or own.");
        if ($config->protection === $target) {
            throw ServiceError::invalid("It already uses {$target->label()}.");
        }
        $held = $this->state->held($config);
        if ($config->isEncrypted() && ! $held instanceof HeldContainer) {
            throw $this->state->lockedError($config);
        }
        $session = $held instanceof HeldContainer ? $held->session : resolve(OpenContainer::class)->execute($config);

        [$newKey, $seal, $encryption] = match ($target) {
            Protection::None => [null, null, null],
            Protection::Keyring => (function (): array {
                $key = $this->state->crypto->randomKey();
                try {
                    $seal = $this->state->sealToCheckedKeyring($key);
                } catch (ServiceError $refused) {
                    $this->state->crypto->wipe($key);

                    throw $refused;
                }

                return [$key, $seal, null];
            })(),
            Protection::Own => [$this->sealedKeyFrom($call, $config), null, $this->encryptionFrom($call)],
        };
        $keypair = $this->keypair($config->keypair, $session->masterKey(), $newKey);

        resolve(VaultMigrator::class)->migrate($session, $config->withProtection($target, $seal, $encryption, $keypair), $newKey);
        if (! $held instanceof HeldContainer) {
            // A plain container changed from the CLI: nothing holds it, so its new key is not kept.
            $this->keepOrClose($call, $session);
        }
        $updated = $session->config();
        if ($this->state->isLocked($updated)) {
            // Protected from outside its open viewer: it is locked now, and a locked viewer has no code and no calls.
            $this->state->wipe(ServiceState::keyOf($updated->kind->value, $updated->slug), $call->service, 'lock');
        }
        $ended = $this->endTokens($updated, $call);
        $this->changed($call, $updated, 'protection');

        return ['container' => $this->describe($updated), 'tokens_ended' => $ended];
    }

    /**
     * @return array<string, mixed>
     */
    private function check(Call $call): array
    {
        $config = $this->state->containerOf($call);
        if ($call->connection->kind === 'mcp' && ($call->connection->attributes[NotesMethods::TARGET] ?? null) !== ServiceState::keyOf($config->kind->value, $config->slug)) {
            throw ServiceError::refused('An AI checks only the project or space it picked.');
        }

        return $this->state->whenUnlocked($call, $config, fn (ContainerSession $session): array => [
            'unlocked' => true,
            'items' => count($session->vault()->ids()),
        ]);
    }

    private function keepOrClose(Call $call, ContainerSession $session): void
    {
        if ($call->connection->kind === 'viewer' && $this->state->tuiOf($session->config()) === $call->connection->id && $session->isEncrypted()) {
            $this->state->hold($session, $call->connection->id);

            return;
        }
        $session->close();
    }

    private function keypair(?Keypair $current, ?string $oldKey, ?string $newKey): ?Keypair
    {
        if ($newKey === null) {
            return null;
        }
        if ($current instanceof Keypair && $oldKey !== null) {
            return resolve(Keypairs::class)->rekey($current, $oldKey, $newKey) ?? resolve(Keypairs::class)->generate($newKey);
        }

        return resolve(Keypairs::class)->generate($newKey);
    }

    private function sealedKeyFrom(Call $call, ContainerConfig $config): string
    {
        try {
            return resolve(SealedHandover::class)->open($call->string('sealed_key'), $config, $this->state->runKey());
        } catch (DecryptionFailed) {
            throw ServiceError::invalid('The new key was not sealed to this service run: ask for the run key again.');
        }
    }

    private function encryptionFrom(Call $call): EncryptionConfig
    {
        $data = $call->params['encryption'] ?? null;
        $refused = ServiceError::invalid("'encryption' must be the unlock records made in the client.");
        throw_if(! is_array($data) || ! is_array($data['kdf'] ?? null) || ! is_int($data['kdf']['ops'] ?? null) || ! is_int($data['kdf']['mem'] ?? null)
            || ! is_array($data['unlock'] ?? null) || ! array_is_list($data['unlock']), $refused);
        $records = [];
        foreach ($data['unlock'] as $record) {
            throw_unless(is_array($record), $refused);
            $typed = [];
            foreach ($record as $name => $value) {
                $typed[(string) $name] = $value;
            }
            $records[] = $typed;
        }
        try {
            $encryption = EncryptionConfig::fromArray(['kdf' => ['ops' => $data['kdf']['ops'], 'mem' => $data['kdf']['mem']], 'unlock' => $records]);
        } catch (Throwable) {
            throw $refused;
        }
        if (! $encryption->has(UnlockMethodType::Recovery)) {
            throw ServiceError::invalid('Unlock records always keep their recovery key.');
        }

        return $encryption;
    }

    private function keypairFrom(Call $call): Keypair
    {
        $data = $call->params['keypair'] ?? null;
        if (! is_array($data) || ! is_string($data['public'] ?? null) || ! is_string($data['sealed_secret'] ?? null)) {
            throw ServiceError::invalid("'keypair' must be the keypair made in the client.");
        }

        return Keypair::fromArray(['public' => $data['public'], 'sealed_secret' => $data['sealed_secret']]);
    }

    /**
     * @return array{0: ContainerConfig, 1: ContainerConfig}
     */
    private function pair(Call $call): array
    {
        $project = $this->state->find(ContainerKind::Project, $call->string('project')) ?? throw ServiceError::notFound("There is no project '{$call->string('project')}'.");
        $space = $this->state->find(ContainerKind::Space, $call->string('space')) ?? throw ServiceError::notFound("There is no space '{$call->string('space')}'.");

        return [$project, $space];
    }

    private function changed(Call $call, ContainerConfig $config, string $what): void
    {
        $call->service->emit('container.changed', ['kind' => $config->kind->value, 'slug' => $config->slug, 'what' => $what]);
        $this->state->log->write("{$config->kind->value} {$config->slug} {$what} by {$call->connection->kind}.");
    }
}
