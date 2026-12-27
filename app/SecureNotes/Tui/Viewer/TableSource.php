<?php

declare(strict_types=1);

namespace App\SecureNotes\Tui\Viewer;

use App\SecureNotes\Data\Table;
use RuntimeException;
use TheVosCache\McpSuite\Service\Server\ServiceError;

/**
 * Where a table the TableEditor edits lives: a table note, or a table field of the project info. Every change goes to
 * the service at once and gives the table as it is stored after it. A `conflict` means it was changed elsewhere since it
 * was read; it has been read again then.
 */
interface TableSource
{
    /** The table as it was last read or saved. */
    public function table(): Table;

    /**
     * Where a row of an earlier table() is now; null when it is gone.
     *
     * @param  array{id: string, cells: list<string>}  $row
     */
    public function findRow(array $row): ?int;

    /** What the editor's pane is called, such as "Table: conneqt/Systems". */
    public function title(): string;

    /** Whether the user may add, rename and remove columns. */
    public function mayChangeColumns(): bool;

    /** @throws ServiceError|RuntimeException */
    public function setCell(string $rowId, string $column, string $value): void;

    /**
     * A new empty row after this one, or as the first.
     *
     * @throws ServiceError|RuntimeException
     */
    public function addRow(?string $afterRowId): void;

    /** @throws ServiceError|RuntimeException */
    public function deleteRow(string $rowId): void;

    /** @throws ServiceError|RuntimeException */
    public function addColumn(string $name): void;

    /** @throws ServiceError|RuntimeException */
    public function renameColumn(string $from, string $to): void;

    /** @throws ServiceError|RuntimeException */
    public function removeColumn(string $name): void;

    /**
     * Picks up a change made elsewhere, from what the viewer already loaded. True when it changed.
     *
     * @throws ServiceError|RuntimeException when the table is no longer there
     */
    public function refresh(): bool;
}
