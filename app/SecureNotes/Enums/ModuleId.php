<?php

declare(strict_types=1);

namespace App\SecureNotes\Enums;

enum ModuleId: string
{
    case Overview = 'overview';
    case Notes = 'notes';
    case Memory = 'memory';
    case Tasks = 'tasks';

    public function label(): string
    {
        return match ($this) {
            self::Overview => 'Overview',
            self::Notes => 'Notes',
            self::Memory => 'Memory',
            self::Tasks => 'Tasks',
        };
    }

    /**
     * Modules that cannot be switched off for a project.
     */
    public function isRequired(): bool
    {
        return $this === self::Overview;
    }
}
