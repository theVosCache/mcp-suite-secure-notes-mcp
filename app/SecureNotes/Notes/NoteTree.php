<?php

declare(strict_types=1);

namespace App\SecureNotes\Notes;

use App\SecureNotes\Data\Note;

/**
 * Turns the flat list of notes into the rows of a folder tree. Folders exist only because notes
 * have a folder path such as "decisions/2026", so a folder disappears with its last note.
 * Within a folder, subfolders come first, then notes, both in alphabetical order.
 */
final class NoteTree
{
    /**
     * @param  list<Note>  $notes
     * @param  array<string, true>  $collapsed  folds, by TreeRow::collapseKey()
     * @param  string|null  $space  the slug of the shared space these notes belong to, for the keys of their rows
     * @param  int  $depth  how far the rows are indented, for a space tree below its space row
     * @return list<TreeRow>
     */
    public function rows(array $notes, array $collapsed = [], ?string $space = null, int $depth = 0): array
    {
        $root = $this->emptyNode();

        foreach ($notes as $note) {
            $node = &$root;
            foreach ($note->folder === null ? [] : explode('/', $note->folder) as $segment) {
                $node['folders'][$segment] ??= $this->emptyNode();
                $node = &$node['folders'][$segment];
            }

            $node['notes'][] = $note;
            unset($node);
        }

        return $this->flatten($root, $depth, '', $collapsed, $space);
    }

    /**
     * @return array{folders: array<string, mixed>, notes: list<Note>}
     */
    private function emptyNode(): array
    {
        return ['folders' => [], 'notes' => []];
    }

    /**
     * @param  array{folders: array<string, mixed>, notes: list<Note>}  $node
     * @param  array<string, true>  $collapsed
     * @return list<TreeRow>
     */
    private function flatten(array $node, int $depth, string $parentPath, array $collapsed, ?string $space): array
    {
        $rows = [];

        // Numeric folder names such as "2026" come back as integer keys, so cast them to strings.
        $names = array_map(strval(...), array_keys($node['folders']));
        usort($names, fn (string $a, string $b): int => strcasecmp($a, $b) ?: strcmp($a, $b));

        foreach ($names as $name) {
            $path = $parentPath === '' ? $name : $parentPath.'/'.$name;
            $folder = $node['folders'][$name];
            $expanded = ! isset($collapsed[TreeRow::collapseKey($path, $space)]);

            $rows[] = new TreeRow(
                key: TreeRow::folderKey($path, $space),
                depth: $depth,
                label: $name,
                folderPath: $path,
                note: null,
                expanded: $expanded,
                noteCount: $this->countNotes($folder),
                folderCount: count($folder['folders']),
                space: $space,
            );

            if ($expanded) {
                array_push($rows, ...$this->flatten($folder, $depth + 1, $path, $collapsed, $space));
            }
        }

        $notes = $node['notes'];
        usort($notes, fn (Note $a, Note $b): int => strcasecmp($a->title, $b->title) ?: strcmp($a->id, $b->id));

        foreach ($notes as $note) {
            $rows[] = new TreeRow(TreeRow::noteKey($note->id, $space), $depth, $note->title, null, $note, space: $space);
        }

        return $rows;
    }

    /**
     * @param  array<string, mixed>  $node  a folder: its notes and its folders
     */
    private function countNotes(array $node): int
    {
        $notes = is_array($node['notes'] ?? null) ? count($node['notes']) : 0;
        $folders = is_array($node['folders'] ?? null) ? $node['folders'] : [];

        return $notes + array_sum(array_map(fn (mixed $folder): int => is_array($folder) ? $this->countNotes($folder) : 0, $folders));
    }
}
