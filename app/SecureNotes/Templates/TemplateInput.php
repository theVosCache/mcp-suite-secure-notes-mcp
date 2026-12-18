<?php

declare(strict_types=1);

namespace App\SecureNotes\Templates;

use App\SecureNotes\Containers\ContainerStore;
use App\SecureNotes\Enums\ContainerKind;
use InvalidArgumentException;

/**
 * Turns what is typed in the template forms (comma separated lists) into template values, and back.
 */
final readonly class TemplateInput
{
    public function __construct(private ContainerStore $containers) {}

    /**
     * @return list<string> the non-empty, trimmed items, without repeats
     */
    public static function list(string $typed): array
    {
        return array_values(array_unique(array_filter(array_map(trim(...), explode(',', $typed)), fn (string $item): bool => $item !== '')));
    }

    /**
     * @return list<string> note folders, written as note folders are (slashes, no leading or trailing slash)
     */
    public static function folders(string $typed): array
    {
        return array_values(array_unique(array_filter(array_map(
            fn (string $folder): string => trim((string) preg_replace('#/+#', '/', str_replace('\\', '/', $folder)), '/ '),
            self::list($typed),
        ), fn (string $folder): bool => $folder !== '')));
    }

    /**
     * @return list<string> the slugs of the spaces named (by name or slug)
     *
     * @throws InvalidArgumentException for a name that is no space
     */
    public function spaces(string $typed): array
    {
        return array_values(array_unique(array_map(
            fn (string $name): string => ($this->containers->resolve($name, ContainerKind::Space) ?? throw new InvalidArgumentException("There is no space named '{$name}'."))->slug,
            self::list($typed),
        )));
    }

    /**
     * @param  list<string>  $slugs
     */
    public function spaceNames(array $slugs): string
    {
        return implode(', ', array_map(fn (string $slug): string => $this->containers->find($slug, ContainerKind::Space)->name ?? $slug, $slugs));
    }
}
