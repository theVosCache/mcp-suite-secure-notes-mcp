<?php

declare(strict_types=1);

namespace App\SecureNotes\Containers;

use App\SecureNotes\Data\ContainerConfig;
use App\SecureNotes\Enums\ContainerKind;
use App\SecureNotes\Enums\ModuleId;
use App\SecureNotes\Enums\Protection;
use Illuminate\Support\Str;
use InvalidArgumentException;
use JsonException;
use TheVosCache\McpSuite\Common\Support\AtomicFile;

/**
 * Reads and writes the configs of projects and spaces. Knows nothing about keys: CreateContainer and the
 * protection actions decide what goes in.
 */
final readonly class ContainerStore
{
    public const int MAX_NAME_LENGTH = 120;

    public function __construct(private ContainerPaths $paths) {}

    /**
     * @return list<ContainerConfig> ordered by name
     */
    public function all(ContainerKind $kind = ContainerKind::Project): array
    {
        if (! is_dir($this->paths->root($kind))) {
            return [];
        }

        $containers = [];
        foreach (scandir($this->paths->root($kind)) ?: [] as $entry) {
            $container = $entry === '.' || $entry === '..' ? null : $this->find($entry, $kind);
            if ($container !== null) {
                $containers[] = $container;
            }
        }

        usort($containers, fn (ContainerConfig $a, ContainerConfig $b): int => strcasecmp($a->name, $b->name));

        return $containers;
    }

    /**
     * @return list<ContainerConfig>
     */
    public function spaces(): array
    {
        return $this->all(ContainerKind::Space);
    }

    /**
     * A container by slug, or null when there is none or its config cannot be read.
     */
    public function find(string $slug, ContainerKind $kind = ContainerKind::Project): ?ContainerConfig
    {
        if (preg_match('/^[a-z0-9][a-z0-9-]*$/', $slug) !== 1) {
            return null;
        }

        $path = $this->paths->config($slug, $kind);
        if (! is_file($path)) {
            return null;
        }

        try {
            $data = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);

            // The folder decides what a container is, whatever an edited file claims.
            return is_array($data) ? ContainerConfig::fromArray(['kind' => $kind->value] + $data) : null;
        } catch (JsonException|InvalidArgumentException) {
            return null;
        }
    }

    /**
     * Find a container by slug or by name (case-insensitive).
     */
    public function resolve(string $nameOrSlug, ContainerKind $kind = ContainerKind::Project): ?ContainerConfig
    {
        $nameOrSlug = trim($nameOrSlug);
        if ($nameOrSlug === '') {
            return null;
        }

        return $this->find(Str::slug($nameOrSlug), $kind)
            ?? collect($this->all($kind))->first(fn (ContainerConfig $container): bool => strcasecmp($container->name, $nameOrSlug) === 0);
    }

    /**
     * A config for a new, plain container. Checks the name; writes nothing.
     *
     * @throws InvalidArgumentException
     */
    public function prepare(string $name, ContainerKind $kind = ContainerKind::Project): ContainerConfig
    {
        $name = $this->validName($name, $kind);
        $label = $kind->label();

        $slug = Str::slug($name);
        throw_if($slug === '', InvalidArgumentException::class, "{$label} name must contain letters or numbers.");

        throw_if(is_dir($this->paths->container($slug, $kind)), InvalidArgumentException::class, "{$label} '{$slug}' already exists.");

        return new ContainerConfig(
            id: (string) Str::uuid(),
            name: $name,
            slug: $slug,
            createdAt: now()->toIso8601String(),
            modules: [ModuleId::Notes->value => true],
            settings: [],
            vaultGeneration: 1,
            protection: Protection::None,
            kind: $kind,
        );
    }

    /**
     * A trimmed name that is allowed and not used by another container of the kind (case-insensitive).
     *
     * @throws InvalidArgumentException
     */
    public function validName(string $name, ContainerKind $kind = ContainerKind::Project, ?string $exceptId = null): string
    {
        $name = trim($name);
        $label = $kind->label();

        throw_if($name === '', InvalidArgumentException::class, "{$label} name is required.");

        throw_if(mb_strlen($name) > self::MAX_NAME_LENGTH, InvalidArgumentException::class, "{$label} name must not exceed ".self::MAX_NAME_LENGTH.' characters.');

        foreach ($this->all($kind) as $other) {
            if ($other->id !== $exceptId && strcasecmp($other->name, $name) === 0) {
                throw new InvalidArgumentException("{$label} '{$other->name}' already exists.");
            }
        }

        return $name;
    }

    /**
     * Write a new container: its folder, an empty vault and the config.
     */
    public function create(ContainerConfig $config): void
    {
        if (is_dir($this->paths->container($config->slug, $config->kind))) {
            throw new InvalidArgumentException("{$config->kind->label()} '{$config->slug}' already exists.");
        }

        AtomicFile::ensureDirectory($this->paths->vault($config->slug, $config->vaultGeneration, $config->kind));
        $this->write($config);
    }

    /**
     * Write a config. The links of a space are owned by the link actions, and another process may have changed them
     * since this config was read, so every other save keeps the links on disk.
     */
    public function save(ContainerConfig $config, bool $writeLinks = false): void
    {
        if ($config->isSpace() && ! $writeLinks) {
            $onDisk = $this->find($config->slug, $config->kind);
            if ($onDisk !== null) {
                $config = $config->withLinks($onDisk->links);
            }
        }

        $this->write($config);
    }

    /**
     * Remove vault generations the config no longer points to. Left behind after an interrupted protection change.
     */
    public function pruneVaultGenerations(ContainerConfig $config): void
    {
        foreach (glob($this->paths->container($config->slug, $config->kind).DIRECTORY_SEPARATOR.'vault.*') ?: [] as $directory) {
            if ($directory !== $this->paths->vault($config->slug, $config->vaultGeneration, $config->kind)) {
                AtomicFile::deleteDirectory($directory);
            }
        }
    }

    private function write(ContainerConfig $config): void
    {
        AtomicFile::write(
            $this->paths->config($config->slug, $config->kind),
            json_encode($config->toArray(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR).PHP_EOL,
        );
    }
}
