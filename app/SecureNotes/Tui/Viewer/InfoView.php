<?php

declare(strict_types=1);

namespace App\SecureNotes\Tui\Viewer;

use App\SecureNotes\Data\Table;
use App\SecureNotes\Enums\FieldType;
use PhpTui\Tui\Style\Modifier;
use PhpTui\Tui\Text\Line;
use TheVosCache\McpSuite\Tui\MarkdownRenderer;
use TheVosCache\McpSuite\Tui\Theme;

/**
 * A project's info (project_info.get) as lines to read: each field's name, then its value (markdown for long text, a
 * bullet per list item, a small aligned table for a table). The Overview tab shows all fields, the Project info tab one
 * at a time.
 */
final readonly class InfoView
{
    private const int MAX_CELL = 30;

    public function __construct(private MarkdownRenderer $markdown = new MarkdownRenderer) {}

    /**
     * @param  array<string, mixed>  $info
     * @return list<Line>
     */
    public function all(array $info, int $width): array
    {
        $fields = $info['fields'] ?? [];
        if ($fields === []) {
            return $this->markdown->plain(self::noFields($info), $width, Theme::muted());
        }
        $lines = [];
        foreach ($fields as $index => $field) {
            if ($index > 0) {
                $lines[] = Line::fromString('');
            }
            array_push($lines, ...$this->markdown->plain($field['label'].(isset($field['no_longer_in_template']) ? ' (no longer in the template)' : ''), $width, Theme::accent()->addModifier(Modifier::BOLD)), ...$this->value($field, $width));
        }

        return $lines;
    }

    /**
     * @param  array<string, mixed>  $info
     */
    public static function noFields(array $info): string
    {
        return isset($info['template']['name'])
            ? "The template '{$info['template']['name']}' has no fields yet. Add them on the dashboard's Templates tab."
            : 'This project has no template, so it has no project info fields.';
    }

    /**
     * @param  array<string, mixed>  $field
     */
    public static function typeLabel(array $field): string
    {
        return FieldType::tryFrom((string) ($field['type'] ?? ''))?->label() ?? '';
    }

    /**
     * @param  array<string, mixed>  $field
     */
    public static function isEmpty(array $field): bool
    {
        $value = $field['value'] ?? null;

        return match (true) {
            is_array($value) => $value === [] || ($value['rows'] ?? null) === [],
            default => trim((string) $value) === '',
        };
    }

    /**
     * The table of a table field, with row ids of its own: the project info has none.
     *
     * @param  array<string, mixed>  $field
     */
    public static function tableOf(array $field): Table
    {
        $columns = array_values(array_map(strval(...), $field['value']['columns'] ?? []));

        $rows = [];
        foreach ($field['value']['rows'] ?? [] as $row) {
            $rows[] = [
                'id' => 'row-'.count($rows),
                'cells' => array_map(fn (string $column): string => (string) ($row[$column] ?? ''), $columns),
            ];
        }

        return new Table($columns, $rows);
    }

    /**
     * @param  array<string, mixed>  $field
     * @return list<Line>
     */
    public function value(array $field, int $width): array
    {
        if (self::isEmpty($field)) {
            return $this->markdown->plain('(empty)', $width, Theme::muted());
        }

        return match ($field['type']) {
            'table' => $this->table(self::tableOf($field), $width),
            'list' => array_merge(...array_map(fn (mixed $item): array => $this->markdown->plain('• '.$item, $width), array_values((array) $field['value']))),
            'long_text' => $this->markdown->render((string) $field['value'], $width),
            default => $this->markdown->plain((string) $field['value'], $width),
        };
    }

    /**
     * @return list<Line>
     */
    private function table(Table $table, int $width): array
    {
        $count = count($table->columns);
        $fair = max(4, intdiv(max(4, $width - 2 * ($count - 1)), max(1, $count)));
        $widths = [];
        foreach ($table->columns as $index => $column) {
            $widest = mb_strwidth($column);
            foreach ($table->rows as $row) {
                $widest = max($widest, mb_strwidth($row['cells'][$index]));
            }
            $widths[] = min($widest, self::MAX_CELL, $fair);
        }
        $line = fn (array $cells): string => rtrim(implode('  ', array_map(function (string $cell, int $index) use ($widths): string {
            $cell = mb_strimwidth($cell, 0, $widths[$index], '…');

            return $cell.str_repeat(' ', max(0, $widths[$index] - mb_strwidth($cell)));
        }, $cells, array_keys($cells))));

        return [
            Line::fromString($line($table->columns))->patchStyle(Theme::muted()->addModifier(Modifier::BOLD)),
            ...array_map(fn (array $row): Line => Line::fromString($line($row['cells'])), $table->rows),
        ];
    }
}
