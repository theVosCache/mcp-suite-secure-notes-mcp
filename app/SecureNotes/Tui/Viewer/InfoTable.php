<?php

declare(strict_types=1);

namespace App\SecureNotes\Tui\Viewer;

use App\SecureNotes\Data\Table;
use TheVosCache\McpSuite\Service\Server\ServiceError;

/**
 * A table field of the project info. The service takes all of its rows at once, so before a change the info is read
 * again: when someone else changed it, that is a conflict. Its columns come from the project's template.
 */
final class InfoTable implements TableSource
{
    private Table $table;

    private string $label = '';

    private ?string $updatedAt = null;

    public function __construct(private readonly ViewerData $viewer, private readonly string $key)
    {
        $this->table = $this->take($viewer->info);
    }

    public function table(): Table
    {
        return $this->table;
    }

    public function title(): string
    {
        return 'Project info: '.$this->label;
    }

    public function mayChangeColumns(): bool
    {
        return false;
    }

    public function setCell(string $rowId, string $column, string $value): void
    {
        $this->save(fn (Table $table): Table => $table->withRowUpdated($rowId, [$column => $value]));
    }

    public function addRow(?string $afterRowId): void
    {
        $this->save(fn (Table $table): Table => $table->withRows([[]], $afterRowId === null ? null : $table->rowIndex($afterRowId))[0]);
    }

    public function deleteRow(string $rowId): void
    {
        $this->save(fn (Table $table): Table => $table->withoutRows([$rowId]));
    }

    public function addColumn(string $name): void
    {
        throw $this->fixed();
    }

    public function renameColumn(string $from, string $to): void
    {
        throw $this->fixed();
    }

    public function removeColumn(string $name): void
    {
        throw $this->fixed();
    }

    public function refresh(): bool
    {
        if (($this->viewer->info['updated_at'] ?? null) === $this->updatedAt || $this->viewer->info === []) {
            return false;
        }
        $this->table = $this->take($this->viewer->info);

        return true;
    }

    /**
     * @param  callable(Table): Table  $change
     */
    private function save(callable $change): void
    {
        $now = $this->viewer->backend->call('project_info.get');
        if (($now['updated_at'] ?? null) !== $this->updatedAt) {
            $this->table = $this->take($now);

            throw new ServiceError('conflict', 'The project info was changed elsewhere.');
        }
        $table = $change($this->table);
        $this->viewer->saveInfo([$this->key => array_map(fn (array $row): array => array_combine($table->columns, $row['cells']), $table->rows)]);
        $this->table = $this->take($this->viewer->backend->call('project_info.get'));
    }

    /**
     * @param  array<string, mixed>  $info  as project_info.get gives it
     */
    private function take(array $info): Table
    {
        $this->updatedAt = $info['updated_at'] ?? null;
        foreach ($info['fields'] ?? [] as $field) {
            if ($field['key'] === $this->key) {
                $this->label = (string) $field['label'];

                return InfoView::tableOf($field);
            }
        }

        throw new ServiceError('not_found', 'The project no longer has this field.');
    }

    private function fixed(): ServiceError
    {
        return ServiceError::refused("The columns come from the project's template (the dashboard's Templates tab).");
    }
}
