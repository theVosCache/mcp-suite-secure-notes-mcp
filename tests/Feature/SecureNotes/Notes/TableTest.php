<?php

declare(strict_types=1);

use App\SecureNotes\Data\Table;

it('needs one to thirty unique, non-empty columns', function () {
    expect(fn () => new Table([]))->toThrow(InvalidArgumentException::class, 'at least one column')
        ->and(fn () => new Table(array_map(fn ($i) => "c{$i}", range(1, 31))))->toThrow(InvalidArgumentException::class, 'at most 30 columns')
        ->and(fn () => new Table(['Name', 'name']))->toThrow(InvalidArgumentException::class, "'name' appears twice")
        ->and(fn () => new Table(['Name', ' ']))->toThrow(InvalidArgumentException::class, 'must not be empty')
        ->and(fn () => new Table([str_repeat('x', 61)]))->toThrow(InvalidArgumentException::class, '60 characters')
        ->and(Table::withColumns([' Name ', '', 'Type'])->columns)->toBe(['Name', 'Type']);
});

it('adds rows by column name, with ids, empty cells and single-line text', function () {
    [$table, $ids] = Table::withColumns(['Name', 'Type'])->withRows([['Name' => 'SAP', 'type' => 'ERP'], ['Name' => "Akeneo\nPIM"]]);

    expect($ids)->toHaveCount(2)->each->toMatch('/^[0-9a-f]{12}$/')
        ->and($table->rows[0]['cells'])->toBe(['SAP', 'ERP'])
        ->and($table->rows[1]['cells'])->toBe(['Akeneo PIM', ''])
        ->and($table->forAi()['rows'][0])->toBe(['id' => $ids[0], 'Name' => 'SAP', 'Type' => 'ERP'])
        ->and(fn () => $table->withRows([['Nope' => 'x']]))->toThrow(InvalidArgumentException::class, "Unknown column 'Nope'. The columns are: Name, Type.");

    [$inserted, $new] = $table->withRows([['Name' => 'Between']], 0);
    expect(array_column($inserted->rows, 'id'))->toBe([$ids[0], $new[0], $ids[1]]);
});

it('updates and deletes rows by id', function () {
    [$table, [$a, $b]] = Table::withColumns(['Name', 'Type'])->withRows([['Name' => 'SAP'], ['Name' => 'Exact']]);

    $updated = $table->withRowUpdated($b, ['Type' => 'ERP']);
    expect($updated->rows[1]['cells'])->toBe(['Exact', 'ERP'])
        ->and($updated->withoutRows([$a])->rows)->toHaveCount(1)
        ->and(fn () => $table->withRowUpdated('nope', ['Type' => 'x']))->toThrow(InvalidArgumentException::class, "Row 'nope' not found")
        ->and(fn () => $table->withoutRows([$a, 'nope']))->toThrow(InvalidArgumentException::class, 'not found');
});

it('adds, renames and removes columns, keeping the cells in line', function () {
    [$table] = Table::withColumns(['Name', 'Type'])->withRows([['Name' => 'SAP', 'Type' => 'ERP']]);

    $table = $table->withColumnAdded('Status')->withColumnRenamed('type', 'Kind')->withoutColumn('Name');

    expect($table->columns)->toBe(['Kind', 'Status'])
        ->and($table->rows[0]['cells'])->toBe(['ERP', ''])
        ->and(fn () => $table->withoutColumn('Kind')->withoutColumn('Status'))->toThrow(InvalidArgumentException::class, 'at least one column')
        ->and(fn () => $table->withColumnRenamed('Kind', 'Status'))->toThrow(InvalidArgumentException::class, 'appears twice');
});

it('limits rows and cells', function () {
    $table = Table::withColumns(['Name']);

    expect(fn () => $table->withRows([['Name' => str_repeat('x', 2001)]]))->toThrow(InvalidArgumentException::class, '2000 characters')
        ->and(fn () => $table->withRows(array_fill(0, 2001, ['Name' => 'x'])))->toThrow(InvalidArgumentException::class, 'at most 2000 rows');
});
