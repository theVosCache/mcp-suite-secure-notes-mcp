<?php

declare(strict_types=1);

namespace App\SecureNotes\Tui\Viewer;

use App\SecureNotes\Data\Table;
use TheVosCache\McpSuite\Service\Server\ServiceError;

/**
 * A table note, changed through the service with its update time, so a change an AI made in the meantime is never
 * overwritten.
 */
final class NoteTable implements TableSource
{
    /**
     * @param  array<string, mixed>  $note  as notes.get gives it
     * @param  string|null  $space  the linked space it is in
     */
    public function __construct(private readonly ViewerData $viewer, private array $note, private readonly ?string $space) {}

    /**
     * @return array<string, mixed>
     */
    public function note(): array
    {
        return $this->note;
    }

    public function table(): Table
    {
        return Table::fromStored((array) $this->note['table']);
    }

    public function findRow(array $row): ?int
    {
        $at = array_search($row['id'], array_column($this->table()->rows, 'id'), true);

        return $at === false ? null : $at;
    }

    public function title(): string
    {
        return 'Table: '.$this->note['path'];
    }

    public function mayChangeColumns(): bool
    {
        return true;
    }

    public function setCell(string $rowId, string $column, string $value): void
    {
        $this->save('notes.row.update', ['row_id' => $rowId, 'cells' => [$column => $value]]);
    }

    public function addRow(?string $afterRowId): void
    {
        $this->save('notes.rows.add', ['rows' => [[$this->table()->columns[0] => '']], 'after_row_id' => $afterRowId]);
    }

    public function deleteRow(string $rowId): void
    {
        $this->save('notes.rows.delete', ['row_ids' => [$rowId]]);
    }

    public function addColumn(string $name): void
    {
        $this->save('notes.update', ['add_columns' => [$name]]);
    }

    public function renameColumn(string $from, string $to): void
    {
        $this->save('notes.update', ['rename_columns' => [$from => $to]]);
    }

    public function removeColumn(string $name): void
    {
        $this->save('notes.update', ['remove_columns' => [$name]]);
    }

    /**
     * @param  string  $readAt  the update time of the note the form was filled from: a form keeps its old values, so it
     *                          must not save over a change it never showed, also not at a second try
     */
    public function changeMeta(string $title, string $folder, string $summary, string $readAt): void
    {
        $this->save('notes.update', ['title' => $title, 'folder' => $folder, 'summary' => $summary, 'expected_updated_at' => $readAt]);
    }

    public function refresh(): bool
    {
        $entry = $this->viewer->entry((string) $this->note['id'], $this->space);
        throw_if($entry === null, ServiceError::class, 'not_found', 'The note is no longer there.');
        if ($entry['updated_at'] === $this->note['updated_at']) {
            return false;
        }

        return $this->read();
    }

    /**
     * @param  array<string, mixed>  $change
     */
    private function save(string $method, array $change): void
    {
        try {
            $this->note = $this->viewer->backend->call($method, [...$this->ref(), 'expected_updated_at' => $this->note['updated_at'], ...$change])['note'];
        } catch (ServiceError $error) {
            if ($error->errorCode === 'conflict') {
                $this->read();
            }

            throw $error;
        }
        $this->viewer->reload();
    }

    private function read(): bool
    {
        $note = $this->viewer->backend->call('notes.get', $this->ref())['note'];
        if (! isset($note['table']) || $note['updated_at'] === $this->note['updated_at']) {
            return false;
        }
        $this->note = $note;

        return true;
    }

    /**
     * @return array<string, string>
     */
    private function ref(): array
    {
        return ['id' => (string) $this->note['id'], ...($this->space === null ? [] : ['space' => $this->space])];
    }
}
