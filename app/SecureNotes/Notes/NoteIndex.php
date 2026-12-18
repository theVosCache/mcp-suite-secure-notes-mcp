<?php

declare(strict_types=1);

namespace App\SecureNotes\Notes;

use App\SecureNotes\Containers\ContainerSession;
use App\SecureNotes\Data\Note;

/**
 * The notes index exactly as an AI gets it from notes_index: every note with its id, path and summary, sorted by
 * path. For a project also every linked space, with its link mode (a locked one without its notes). A TUI's
 * Notes Index tab shows the same, so the user sees what AIs read.
 */
final class NoteIndex
{
    /**
     * @param  list<LinkedSpace>  $spaces  the project's linked spaces, as the service resolved them for this call
     * @return array{space: array{name: string, notes: list<array<string, mixed>>}}|array{project: array{name: string, notes: list<array<string, mixed>>}, spaces: list<array<string, mixed>>}
     */
    public function build(ContainerSession $session, ?string $folder = null, array $spaces = []): array
    {
        $own = ['name' => $session->config()->name, 'notes' => $this->entries($session, $folder)];
        if ($session->config()->isSpace()) {
            return ['space' => $own];
        }

        return [
            'project' => $own,
            'spaces' => array_map(fn (LinkedSpace $space): array => [
                'slug' => $space->slug,
                'name' => $space->name,
                'mode' => $space->mode->value,
                ...($space->session === null || $space->isLocked()
                    ? ['locked' => true]
                    : ['notes' => $this->entries($space->session, $folder)]),
            ], $spaces),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function entries(ContainerSession $session, ?string $folder): array
    {
        $notes = new NoteService($session);
        $only = $folder === null ? null : $notes->normalizeFolder($folder);

        $matching = array_filter($notes->all(), fn (Note $note): bool => $only === null
            || $note->folder === $only
            || str_starts_with((string) $note->folder, $only.'/'));
        usort($matching, fn (Note $a, Note $b): int => strcasecmp($a->path(), $b->path()));

        return array_map(fn (Note $note): array => $note->indexEntry(), $matching);
    }
}
