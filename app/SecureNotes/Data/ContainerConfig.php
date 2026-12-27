<?php

declare(strict_types=1);

namespace App\SecureNotes\Data;

use App\SecureNotes\Enums\ContainerKind;
use App\SecureNotes\Enums\ModuleId;
use App\SecureNotes\Enums\Protection;
use InvalidArgumentException;
use LogicException;

/**
 * The plain-text config of a project or a space (a "container"): who it is, how it is protected and, for a space,
 * which projects are linked to it.
 */
final readonly class ContainerConfig
{
    public const int VERSION = 2;

    /**
     * @param  array<string, bool>  $modules
     * @param  array<string, mixed>  $settings
     * @param  KeyringSeal|null  $keyring  the master key sealed to the keyring, only for Protection::Keyring
     * @param  EncryptionConfig|null  $encryption  the container's own unlock records, only for Protection::Own
     * @param  Keypair|null  $keypair  for encrypted containers; the secret half is encrypted with the master key
     * @param  list<SpaceLink>  $links  for a space: the projects linked to it
     */
    public function __construct(
        public string $id,
        public string $name,
        public string $slug,
        public string $createdAt,
        public array $modules,
        public array $settings,
        public int $vaultGeneration,
        public Protection $protection = Protection::None,
        public ?KeyringSeal $keyring = null,
        public ?EncryptionConfig $encryption = null,
        public ContainerKind $kind = ContainerKind::Project,
        public ?Keypair $keypair = null,
        public array $links = [],
    ) {
        throw_if(($protection === Protection::Keyring) !== ($keyring !== null), InvalidArgumentException::class, 'A container protected by the keyring needs a keyring seal, and only then.');

        throw_if(($protection === Protection::Own) !== ($encryption !== null), InvalidArgumentException::class, 'A container with its own password needs unlock records, and only then.');

        throw_if($kind === ContainerKind::Project && $links !== [], InvalidArgumentException::class, 'Only a space has links.');
    }

    /**
     * @param  array<string, mixed>  $data
     *
     * @throws InvalidArgumentException when the data is not a valid config
     */
    public static function fromArray(array $data): self
    {
        $protection = Protection::tryFrom((string) ($data['protection'] ?? ''))
            ?? throw new InvalidArgumentException('Unknown protection.');

        return new self(
            id: (string) $data['id'],
            name: (string) $data['name'],
            slug: (string) $data['slug'],
            createdAt: (string) $data['created_at'],
            modules: array_map(boolval(...), (array) ($data['modules'] ?? [])),
            settings: (array) ($data['settings'] ?? []),
            vaultGeneration: (int) ($data['vault_generation'] ?? 1),
            protection: $protection,
            keyring: isset($data['keyring']) ? KeyringSeal::fromArray($data['keyring']) : null,
            encryption: isset($data['encryption']) ? EncryptionConfig::fromArray($data['encryption']) : null,
            kind: ContainerKind::tryFrom((string) ($data['kind'] ?? '')) ?? ContainerKind::Project,
            keypair: isset($data['keypair']) ? Keypair::fromArray($data['keypair']) : null,
            links: array_map(SpaceLink::fromArray(...), array_values((array) ($data['links'] ?? []))),
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $data = [
            'version' => self::VERSION,
            'kind' => $this->kind->value,
            'id' => $this->id,
            'name' => $this->name,
            'slug' => $this->slug,
            'created_at' => $this->createdAt,
            // Empty maps stay JSON objects, not lists.
            'modules' => (object) $this->modules,
            'settings' => (object) $this->settings,
            'vault_generation' => $this->vaultGeneration,
            'protection' => $this->protection->value,
            'keyring' => $this->keyring?->toArray(),
            'encryption' => $this->encryption?->toArray(),
            'keypair' => $this->keypair?->toArray(),
        ];

        if ($this->isSpace()) {
            $data['links'] = array_map(fn (SpaceLink $link): array => $link->toArray(), $this->links);
        }

        return $data;
    }

    /**
     * The own unlock records of a container with Protection::Own.
     *
     * @throws LogicException for another protection
     */
    public function ownEncryption(): EncryptionConfig
    {
        return $this->encryption ?? throw new LogicException("'{$this->name}' has no password of its own.");
    }

    /**
     * The master key sealed to the keyring, for a container with Protection::Keyring.
     *
     * @throws LogicException for another protection
     */
    public function keyringSeal(): KeyringSeal
    {
        return $this->keyring ?? throw new LogicException("'{$this->name}' is not on the keyring.");
    }

    public function isEncrypted(): bool
    {
        return $this->protection->isEncrypted();
    }

    public function isSpace(): bool
    {
        return $this->kind === ContainerKind::Space;
    }

    public function moduleEnabled(ModuleId $module): bool
    {
        return $module->isRequired() || ($this->modules[$module->value] ?? false);
    }

    /**
     * The slug of the template a project uses, or null (projects without one, spaces).
     */
    public function template(): ?string
    {
        $template = $this->settings['template'] ?? null;

        return is_string($template) && $template !== '' ? $template : null;
    }

    public function withTemplate(?string $template): self
    {
        return $this->copy(['settings' => $template === null ? array_diff_key($this->settings, ['template' => true]) : ['template' => $template] + $this->settings]);
    }

    public function withName(string $name): self
    {
        return $this->copy(['name' => $name]);
    }

    public function withModule(ModuleId $module, bool $enabled): self
    {
        return $this->copy(['modules' => [$module->value => $enabled] + $this->modules]);
    }

    /**
     * A new protection, with what it needs, and optionally a new vault generation.
     */
    public function withProtection(Protection $protection, ?KeyringSeal $keyring, ?EncryptionConfig $encryption, ?Keypair $keypair, ?int $vaultGeneration = null): self
    {
        return $this->copy([
            'protection' => $protection,
            'keyring' => $keyring,
            'encryption' => $encryption,
            'keypair' => $keypair,
            'vaultGeneration' => $vaultGeneration ?? $this->vaultGeneration,
        ]);
    }

    /**
     * Replace the own unlock records (a password change, a hardware key added).
     */
    public function withEncryption(EncryptionConfig $encryption): self
    {
        return $this->copy(['encryption' => $encryption]);
    }

    /**
     * @param  list<SpaceLink>  $links
     */
    public function withLinks(array $links): self
    {
        return $this->copy(['links' => $links]);
    }

    public function linkFor(string $projectId): ?SpaceLink
    {
        foreach ($this->links as $link) {
            if ($link->projectId === $projectId) {
                return $link;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $changes  constructor arguments to replace, by name
     */
    private function copy(array $changes): self
    {
        return new self(...array_merge([
            'id' => $this->id,
            'name' => $this->name,
            'slug' => $this->slug,
            'createdAt' => $this->createdAt,
            'modules' => $this->modules,
            'settings' => $this->settings,
            'vaultGeneration' => $this->vaultGeneration,
            'protection' => $this->protection,
            'keyring' => $this->keyring,
            'encryption' => $this->encryption,
            'kind' => $this->kind,
            'keypair' => $this->keypair,
            'links' => $this->links,
        ], $changes));
    }
}
