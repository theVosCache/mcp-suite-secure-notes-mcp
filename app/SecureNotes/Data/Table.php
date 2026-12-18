<?php

declare(strict_types=1);

namespace App\SecureNotes\Data;

use InvalidArgumentException;

/**
 * The content of a table note: named columns and rows of text cells. Every row has a random id, so an AI can change
 * or delete one row without resending the table, and a row added in between does not shift what it points at.
 * Immutable: every change returns a new table, checked against the limits.
 */
final readonly class Table
{
    public const int MAX_COLUMNS = 30;

    public const int MAX_COLUMN_NAME = 60;

    public const int MAX_ROWS = 2000;

    public const int MAX_CELL = 2000;

    /**
     * @param  list<string>  $columns
     * @param  list<array{id: string, cells: list<string>}>  $rows  each row has one cell per column
     */
    public function __construct(
        public array $columns,
        public array $rows = [],
    ) {
        throw_if($columns === [], InvalidArgumentException::class, 'A table needs at least one column.');

        throw_if(count($columns) > self::MAX_COLUMNS, InvalidArgumentException::class, 'A table can have at most '.self::MAX_COLUMNS.' columns.');

        $seen = [];
        foreach ($columns as $column) {
            throw_if(trim($column) === '' || $column !== trim($column), InvalidArgumentException::class, 'Column names must not be empty or start or end with spaces.');

            throw_if(mb_strlen($column) > self::MAX_COLUMN_NAME, InvalidArgumentException::class, 'Column names must not exceed '.self::MAX_COLUMN_NAME.' characters.');

            throw_if(isset($seen[mb_strtolower($column)]), InvalidArgumentException::class, "Column '{$column}' appears twice.");

            $seen[mb_strtolower($column)] = true;
        }

        throw_if(count($rows) > self::MAX_ROWS, InvalidArgumentException::class, 'A table can have at most '.self::MAX_ROWS.' rows.');

        foreach ($rows as $row) {
            throw_if(count($row['cells']) !== count($columns), InvalidArgumentException::class, 'Every row needs one cell per column.');

            foreach ($row['cells'] as $cell) {
                throw_if(mb_strlen($cell) > self::MAX_CELL, InvalidArgumentException::class, 'A cell must not exceed '.self::MAX_CELL.' characters.');
            }
        }
    }

    /**
     * A table from column names as typed: trimmed, empty ones dropped.
     *
     * @param  list<string>  $columns
     */
    public static function withColumns(array $columns): self
    {
        return new self(array_values(array_filter(array_map(trim(...), $columns), fn (string $column): bool => $column !== '')));
    }

    /**
     * @param  array<string, mixed>  $data  as stored
     */
    public static function fromStored(array $data): self
    {
        $columns = array_values(array_map(strval(...), (array) ($data['columns'] ?? [])));
        $rows = [];
        foreach ((array) ($data['rows'] ?? []) as $row) {
            $cells = array_map(strval(...), array_values((array) ($row['cells'] ?? [])));
            $rows[] = ['id' => (string) ($row['id'] ?? self::newRowId()), 'cells' => array_slice(array_pad($cells, count($columns), ''), 0, count($columns))];
        }

        return new self($columns, $rows);
    }

    /**
     * @return array{columns: list<string>, rows: list<array{id: string, cells: list<string>}>}
     */
    public function toStored(): array
    {
        return ['columns' => $this->columns, 'rows' => $this->rows];
    }

    /**
     * Rows as objects keyed by column name, the easiest shape for an AI to read.
     *
     * @return array{columns: list<string>, rows: list<array<string, string>>}
     */
    public function forAi(): array
    {
        return [
            'columns' => $this->columns,
            'rows' => array_map(fn (array $row): array => ['id' => $row['id']] + array_combine($this->columns, $row['cells']), $this->rows),
        ];
    }

    public function column(string $name): int
    {
        foreach ($this->columns as $index => $column) {
            if (mb_strtolower($column) === mb_strtolower(trim($name))) {
                return $index;
            }
        }

        throw new InvalidArgumentException("Unknown column '{$name}'. The columns are: ".implode(', ', $this->columns).'.');
    }

    public function rowIndex(string $rowId): int
    {
        foreach ($this->rows as $index => $row) {
            if ($row['id'] === $rowId) {
                return $index;
            }
        }

        throw new InvalidArgumentException("Row '{$rowId}' not found.");
    }

    /**
     * Add rows given as cells by column name, after the row at $after (or at the end). Missing cells are empty.
     *
     * @param  list<array<string, string>>  $rows
     * @return array{0: self, 1: list<string>} the new table and the ids of the new rows
     */
    public function withRows(array $rows, ?int $after = null): array
    {
        $new = [];
        foreach ($rows as $values) {
            $cells = array_fill(0, count($this->columns), '');
            foreach ($values as $name => $value) {
                $cells[$this->column((string) $name)] = $this->cell($value);
            }

            $new[] = ['id' => self::newRowId(), 'cells' => array_values($cells)];
        }

        $position = $after === null ? count($this->rows) : $after + 1;
        $all = $this->rows;
        array_splice($all, $position, 0, $new);

        return [new self($this->columns, $all), array_column($new, 'id')];
    }

    /**
     * @param  array<string, string>  $values  cells by column name; the others stay
     */
    public function withRowUpdated(string $rowId, array $values): self
    {
        $index = $this->rowIndex($rowId);
        $rows = $this->rows;
        $cells = $rows[$index]['cells'];
        foreach ($values as $name => $value) {
            $cells[$this->column((string) $name)] = $this->cell($value);
        }
        $rows[$index] = ['id' => $rows[$index]['id'], 'cells' => array_values($cells)];

        return new self($this->columns, $rows);
    }

    /**
     * @param  list<string>  $rowIds
     */
    public function withoutRows(array $rowIds): self
    {
        foreach ($rowIds as $rowId) {
            $this->rowIndex($rowId);
        }

        return new self($this->columns, array_values(array_filter($this->rows, fn (array $row): bool => ! in_array($row['id'], $rowIds, true))));
    }

    public function withColumnAdded(string $name): self
    {
        return new self(
            [...$this->columns, trim($name)],
            array_map(fn (array $row): array => ['id' => $row['id'], 'cells' => [...$row['cells'], '']], $this->rows),
        );
    }

    public function withColumnRenamed(string $from, string $to): self
    {
        $columns = $this->columns;
        $columns[$this->column($from)] = trim($to);

        return new self(array_values($columns), $this->rows);
    }

    public function withoutColumn(string $name): self
    {
        $index = $this->column($name);
        $columns = $this->columns;
        array_splice($columns, $index, 1);

        return new self($columns, array_map(function (array $row) use ($index): array {
            array_splice($row['cells'], $index, 1);

            return $row;
        }, $this->rows));
    }

    private function cell(mixed $value): string
    {
        throw_if(! is_scalar($value) && $value !== null, InvalidArgumentException::class, 'Cell values must be text.');

        return str_replace(["\r\n", "\r", "\n"], ' ', (string) $value);
    }

    private static function newRowId(): string
    {
        return bin2hex(random_bytes(6));
    }
}
