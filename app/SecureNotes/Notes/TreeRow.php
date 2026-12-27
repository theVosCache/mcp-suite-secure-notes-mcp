<?php

declare(strict_types=1);

namespace App\SecureNotes\Notes;

use App\SecureNotes\Data\Note;

/**
 * One visible line of the notes tree: either a folder or a note.
 */
final readonly class TreeRow
{
    public function __construct(
        public string $key,
        public int $depth,
        public string $label,
        public ?string $folderPath,
        public ?Note $note,
        public bool $expanded = false,
        public int $noteCount = 0,
        public int $folderCount = 0,
        public ?string $space = null,
        public bool $locked = false,
        public string $mode = '',
    ) {}

    public function isFolder(): bool
    {
        return $this->folderPath !== null;
    }

    /**
     * The row of a shared space itself, the parent of that space's own folders and notes.
     */
    public function isSpace(): bool
    {
        return $this->space !== null && $this->folderPath === null && $this->note === null;
    }

    /**
     * The row of the project itself, shown while it has no notes of its own: a place to write the first one.
     */
    public function isProject(): bool
    {
        return $this->space === null && $this->folderPath === null && $this->note === null;
    }

    public static function folderKey(string $path, ?string $space = null): string
    {
        return self::scope($space).'folder:'.$path;
    }

    public static function noteKey(string $id, ?string $space = null): string
    {
        return self::scope($space).'note:'.$id;
    }

    public static function spaceKey(string $space): string
    {
        return 'space:'.$space;
    }

    /**
     * Folds are remembered by this key: a plain path for the project's own folders, and a prefixed one for
     * the folders of a space, so equal folder names in different places do not fold together.
     */
    public static function collapseKey(string $path, ?string $space = null): string
    {
        return self::scope($space).$path;
    }

    private static function scope(?string $space): string
    {
        return $space === null ? '' : 'space:'.$space.':';
    }
}
