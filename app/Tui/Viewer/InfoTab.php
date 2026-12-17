<?php

declare(strict_types=1);

namespace App\Tui\Viewer;

use TheVosCache\McpSuite\Tui\Form;

/**
 * The project info: the fields of its template with their values. e changes a text (a line), a long text or a list
 * (one item per line, in the editor). The service saves only what it previewed: the TUI asks for the preview and
 * confirms it in one go, since the user typed the change here.
 */
final class InfoTab extends ViewerListTab
{
    public function title(): string
    {
        $waiting = count($this->viewer->infoRequests);

        return 'Project info'.($waiting === 0 ? '' : " ({$waiting})");
    }

    protected function listTitle(): string
    {
        return 'Fields'.(isset($this->viewer->info['template']['name']) ? " ({$this->viewer->info['template']['name']})" : '');
    }

    protected function detailTitle(): string
    {
        return (string) ($this->field()['label'] ?? 'Field');
    }

    protected function empty(): string
    {
        return 'This project has no template fields.';
    }

    protected function items(): array
    {
        return array_values(array_map(fn (array $field): string => $field['label'].(self::isEmpty($field) ? '' : ' ✓'), $this->viewer->info['fields'] ?? []));
    }

    protected function detail(): string
    {
        $field = $this->field();
        $requests = '';
        if ($this->viewer->infoRequests !== []) {
            $lines = array_map(fn (array $request): string => "  {$request['client']} (says so itself): {$request['summary']}", $this->viewer->infoRequests);
            $requests = "AI requests (a approves the first, r denies it):\n".implode("\n", $lines)."\n\n";
        }

        return $requests.match ($field['type'] ?? '') {
            'list' => implode("\n", array_map(fn (string $item): string => "- {$item}", (array) ($field['value'] ?? []))),
            'table' => $this->table((array) ($field['value'] ?? [])),
            default => (string) ($field['value'] ?? ''),
        };
    }

    protected function keys(): string
    {
        return '↑↓ choose · e change the field'.($this->viewer->infoRequests === [] ? '' : ' · a approve / r deny the AI request').' · Tab next tab · Esc lock';
    }

    protected function key(string $char): void
    {
        $request = $this->viewer->infoRequests[0] ?? null;
        if ($request !== null && $char === 'a') {
            $this->viewer->act('project_info.approve', ['id' => $request['id']], "Saved: {$request['summary']}.");

            return;
        }
        if ($request !== null && $char === 'r') {
            $this->viewer->act('project_info.deny', ['id' => $request['id']], "Denied: {$request['summary']}.");

            return;
        }
        $field = $this->field();
        if ($char !== 'e' || $field === []) {
            return;
        }
        match ($field['type']) {
            'text' => $this->openForm(
                (new Form("Change {$field['label']}", 'One line.'))->text('value', $field['label'], (string) ($field['value'] ?? '')),
                fn (Form $form): bool => $this->save($field, trim($form->value('value'))),
            ),
            'long_text' => $this->edit("Change {$field['label']}", (string) ($field['value'] ?? ''), fn (string $text): bool => $this->save($field, $text)),
            'list' => $this->edit("Change {$field['label']} (one item per line)", implode("\n", (array) ($field['value'] ?? [])), fn (string $text): bool => $this->save(
                $field,
                array_values(array_filter(array_map(trim(...), explode("\n", $text)), fn (string $item): bool => $item !== '')),
            )),
            default => $this->data->message->set('A table field is changed by an AI (project_info_update) or in a later version of this screen.', true),
        };
    }

    /**
     * @param  array<string, mixed>  $field
     * @param  string|list<string>  $value
     */
    private function save(array $field, string|array $value): bool
    {
        $values = [$field['key'] => $value];
        $preview = $this->data->act('project_info.update', ['values' => $values]);
        if ($preview === null) {
            return false;
        }

        return $this->change('project_info.update', ['values' => $values, 'confirmation' => $preview['confirmation']], "Saved {$field['label']}.");
    }

    /**
     * @param  array<string, mixed>  $table
     */
    private function table(array $table): string
    {
        $columns = $table['columns'] ?? [];
        $lines = [implode(' | ', $columns)];
        foreach ($table['rows'] ?? [] as $row) {
            $lines[] = implode(' | ', array_map(fn (string $column): string => (string) ($row[$column] ?? ''), $columns));
        }

        return implode("\n", $lines);
    }

    /**
     * @param  array<string, mixed>  $field
     */
    private static function isEmpty(array $field): bool
    {
        $value = $field['value'] ?? null;

        return $value === null || $value === '' || $value === [] || (is_array($value) && ($value['rows'] ?? null) === []);
    }

    /**
     * @return array<string, mixed>
     */
    private function field(): array
    {
        return $this->viewer->info['fields'][$this->selected] ?? [];
    }
}
