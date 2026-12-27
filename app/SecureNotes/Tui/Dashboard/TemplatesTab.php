<?php

declare(strict_types=1);

namespace App\SecureNotes\Tui\Dashboard;

use App\SecureNotes\Tui\ListTab;
use TheVosCache\McpSuite\Tui\Form;

/**
 * The project templates: their fields, note folders and the spaces a new project links. n new, c copy, d delete (not
 * while a project uses it). Fields are changed through `template.save` (a later screen edits them here).
 */
final class TemplatesTab extends ListTab
{
    public function __construct(private readonly DashboardData $dashboard)
    {
        parent::__construct($dashboard);
    }

    public function title(): string
    {
        return 'Templates';
    }

    protected function listTitle(): string
    {
        return 'Templates';
    }

    protected function detailTitle(): string
    {
        return (string) ($this->current()['name'] ?? 'Template');
    }

    protected function items(): array
    {
        return array_map(fn (array $t): string => sprintf('%-14s %s', $t['slug'], $t['name']), $this->dashboard->templates);
    }

    protected function itemKeys(): array
    {
        return array_map(fn (array $template): string => "slug:{$template['slug']}", $this->dashboard->templates);
    }

    protected function detail(): string
    {
        $t = $this->current();
        $lines = [(string) ($t['description'] ?? ''), '', 'Fields'];
        foreach ($t['fields'] ?? [] as $field) {
            $lines[] = "  {$field['label']} ({$field['type']})";
        }
        $lines[] = '';
        $lines[] = 'Note folders  '.implode(', ', $t['note_folders'] ?? []);
        $lines[] = 'Links         '.implode(', ', $t['links'] ?? []);
        $lines[] = 'Used by       '.(($t['used_by'] ?? []) === [] ? 'none' : implode(', ', $t['used_by']));

        return implode("\n", $lines);
    }

    protected function keys(): string
    {
        return '↑↓ choose · n new · c copy · d delete (asks) · Tab next tab';
    }

    protected function key(string $char): void
    {
        $t = $this->current();
        match ($char) {
            'n' => $this->openForm(
                (new Form('New template', 'Fields come later.'))->text('name', 'Name')->text('description', 'Description'),
                fn (Form $form): bool => $this->change('template.create', ['name' => trim($form->value('name')), 'description' => trim($form->value('description'))], 'Made the template.'),
            ),
            'c' => $t === [] ? null : $this->openForm(
                (new Form("Copy {$t['name']}", 'A new name for the copy.'))->text('name', 'Name', "{$t['name']} (copy)"),
                fn (Form $form): bool => $this->change('template.copy', ['slug' => $t['slug'], 'name' => trim($form->value('name'))], 'Copied the template.'),
            ),
            'd' => $t === [] ? null : $this->ask('Delete template', "Delete {$t['name']}?", 'Delete', function () use ($t): void {
                $this->dashboard->act('template.delete', ['slug' => $t['slug']], "Deleted {$t['name']}.");
            }),
            default => null,
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function current(): array
    {
        return $this->dashboard->templates[$this->selected] ?? [];
    }
}
