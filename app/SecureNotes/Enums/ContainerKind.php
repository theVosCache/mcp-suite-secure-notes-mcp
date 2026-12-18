<?php

declare(strict_types=1);

namespace App\SecureNotes\Enums;

/**
 * What a vault container is: a project, or a space that projects can share.
 */
enum ContainerKind: string
{
    case Project = 'project';
    case Space = 'space';

    public function folder(): string
    {
        return match ($this) {
            self::Project => 'projects',
            self::Space => 'spaces',
        };
    }

    public function file(): string
    {
        return $this->value.'.json';
    }

    public function label(): string
    {
        return match ($this) {
            self::Project => 'Project',
            self::Space => 'Space',
        };
    }
}
