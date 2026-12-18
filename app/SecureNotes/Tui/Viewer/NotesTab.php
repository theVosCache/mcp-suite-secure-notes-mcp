<?php

declare(strict_types=1);

namespace App\SecureNotes\Tui\Viewer;

use TheVosCache\McpSuite\Tui\Form;
use Throwable;

/**
 * The notes of the container and, for a project, of its unlocked linked spaces: the list on the left, the chosen
 * note on the right. ◆ marks a note an AI wrote that waits for review. n new note, e edit the text, t title, folder
 * and summary, d delete. Writing a linked space needs a write link (the service checks it).
 */
final class NotesTab extends ViewerListTab
{
    /** @var array<string, array<string, mixed>> fetched notes by "space|id" and update time */
    private array $fetched = [];

    public function title(): string
    {
        return 'Notes';
    }

    protected function listTitle(): string
    {
        return 'Notes';
    }

    protected function detailTitle(): string
    {
        $entry = $this->entry();

        return $entry === null ? 'Note' : (string) ($entry['path'] ?? 'Note');
    }

    protected function empty(): string
    {
        return 'No notes yet: n writes one.';
    }

    protected function items(): array
    {
        return array_map(
            fn (array $entry): string => (($entry['unreviewed'] ?? false) ? '◆ ' : '  ').($entry['space'] === null ? '' : "[{$entry['space']}] ").$entry['path'],
            $this->entries(),
        );
    }

    protected function detail(): string
    {
        $note = $this->note();
        if ($note === null) {
            return '';
        }
        $head = (string) ($note['summary'] ?? '');
        if (isset($note['table']) && is_array($note['table'])) {
            $columns = $note['table']['columns'] ?? [];
            $lines = [implode(' | ', $columns), str_repeat('-', 40)];
            foreach ($note['table']['rows'] ?? [] as $row) {
                $lines[] = implode(' | ', array_map(fn (string $column): string => (string) ($row[$column] ?? ''), $columns));
            }

            return $head."\n\n".implode("\n", $lines);
        }

        return $head."\n\n".((string) ($note['body'] ?? ''));
    }

    protected function keys(): string
    {
        return '↑↓ choose · n new note · e edit text · t title/folder/summary · d delete (asks) · Tab next tab · Esc lock';
    }

    protected function key(string $char): void
    {
        $entry = $this->entry();
        match ($char) {
            'n' => $this->openForm(
                (new Form('New note', 'Then write its text (Ctrl+S saves). The summary is the line other AIs read in the index.'))
                    ->text('title', 'Title')
                    ->text('folder', 'Folder')
                    ->text('summary', 'Summary'),
                function (Form $form): bool {
                    $fields = ['title' => trim($form->value('title')), 'folder' => trim($form->value('folder')), 'summary' => trim($form->value('summary'))];
                    $this->edit("New note: {$fields['title']}", '', fn (string $body): bool => $this->change('notes.create', array_filter([...$fields, 'body' => $body], fn (string $value): bool => $value !== ''), "Wrote {$fields['title']}."));

                    return true;
                },
            ),
            'e' => $entry === null ? null : $this->editText($entry),
            't' => $entry === null ? null : $this->editFields($entry),
            'd' => $entry === null ? null : $this->ask('Delete note', "Delete {$entry['path']}? This cannot be undone.", 'Delete', function () use ($entry): void {
                $this->data->act('notes.delete', $this->ref($entry), "Deleted {$entry['path']}.");
            }),
            default => null,
        };
    }

    /**
     * The note's title, folder and summary, against the version read now: a change someone made while the form was
     * open is refused (conflict), not overwritten.
     *
     * @param  array<string, mixed>  $entry
     */
    private function editFields(array $entry): void
    {
        $note = $this->note();
        if ($note === null) {
            return;
        }
        $ref = $this->ref($entry);
        $version = $note['updated_at'] ?? null;
        $this->openForm(
            (new Form("Change {$entry['path']}", 'An empty folder moves it out of its folder.'))
                ->text('title', 'Title', (string) ($note['title'] ?? ''))
                ->text('folder', 'Folder', (string) ($note['folder'] ?? ''))
                ->text('summary', 'Summary', (string) ($note['summary'] ?? '')),
            fn (Form $form): bool => $this->change('notes.update', [
                ...$ref,
                'title' => trim($form->value('title')),
                'folder' => trim($form->value('folder')),
                'summary' => trim($form->value('summary')),
                'expected_updated_at' => $version,
            ], 'Changed it.'),
        );
    }

    /**
     * @param  array<string, mixed>  $entry
     */
    private function editText(array $entry): void
    {
        $note = $this->note();
        if ($note === null || isset($note['table'])) {
            $this->data->message->set('A table is changed by an AI (notes_rows_*) or in a later version of this screen.', true);

            return;
        }
        $this->edit("Edit {$entry['path']}", (string) ($note['body'] ?? ''), fn (string $body): bool => $this->change('notes.update', [
            ...$this->ref($entry),
            'body' => $body,
            'expected_updated_at' => $note['updated_at'] ?? null,
        ], "Saved {$entry['path']}."));
    }

    /**
     * @param  array<string, mixed>  $entry
     * @return array<string, mixed>
     */
    private function ref(array $entry): array
    {
        return array_filter(['id' => $entry['id'], 'space' => $entry['space']], fn (mixed $value): bool => $value !== null);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function entry(): ?array
    {
        return $this->entries()[$this->selected] ?? null;
    }

    /**
     * Every note of the index: the container's own, then each unlocked linked space's.
     *
     * @return list<array<string, mixed>>
     */
    private function entries(): array
    {
        $index = $this->viewer->index;
        $own = $index['project']['notes'] ?? $index['space']['notes'] ?? [];
        $entries = array_values(array_map(fn (array $note): array => [...$note, 'space' => null], $own));
        foreach ($index['spaces'] ?? [] as $space) {
            foreach ($space['notes'] ?? [] as $note) {
                $entries[] = [...$note, 'space' => $space['slug']];
            }
        }

        return $entries;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function note(): ?array
    {
        $entry = $this->entry();
        if ($entry === null) {
            return null;
        }
        $key = ($entry['space'] ?? '').'|'.$entry['id'].'|'.($entry['updated_at'] ?? '');
        if (! isset($this->fetched[$key])) {
            try {
                $this->fetched = [$key => $this->viewer->backend->call('notes.get', $this->ref($entry))['note']];
            } catch (Throwable $problem) {
                $this->data->message->set($problem->getMessage(), true);

                return null;
            }
        }

        return $this->fetched[$key];
    }
}
