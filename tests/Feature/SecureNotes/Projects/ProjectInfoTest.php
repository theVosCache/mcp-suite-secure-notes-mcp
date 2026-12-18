<?php

declare(strict_types=1);

use App\SecureNotes\Data\ProjectInfo;
use App\SecureNotes\Data\ProjectTemplate;
use App\SecureNotes\Data\Table;
use App\SecureNotes\Data\TemplateField;
use App\SecureNotes\Enums\FieldType;

function infoTemplate(): ProjectTemplate
{
    return (new ProjectTemplate('t', 'T'))
        ->withFieldAdded('Company', FieldType::Text)
        ->withFieldAdded('Folders', FieldType::List)
        ->withFieldAdded('Contacts', FieldType::Table, ['Name', 'Email']);
}

function infoKeys(ProjectInfo $info): array
{
    return array_map(fn (TemplateField $field): string => $field->key, $info->fields);
}

it('starts with the template fields, empty, and keeps values by type', function () {
    $info = (new ProjectInfo)->merged(infoTemplate())
        ->withValue('company', "Mattech\nB.V.", 'now')
        ->withValue('folders', [' ~/project/a ', '', '~/project/b'], 'now');

    expect(infoKeys($info))->toBe(['company', 'folders', 'contacts'])
        ->and($info->value($info->field('company')))->toBe('Mattech B.V.')
        ->and($info->value($info->field('folders')))->toBe(['~/project/a', '~/project/b'])
        ->and($info->isEmpty($info->field('contacts')))->toBeTrue()
        ->and($info->value($info->field('contacts'))->columns)->toBe(['Name', 'Email'])
        ->and(fn () => $info->withValue('folders', 'x', 'now'))->toThrow(InvalidArgumentException::class, 'is a list');
});

it('follows template additions, renames and new columns, and keeps what it holds', function () {
    [$table] = Table::withColumns(['Name', 'Email'])->withRows([['Name' => 'Jan']]);
    $info = (new ProjectInfo)->merged(infoTemplate())
        ->withValue('company', 'Mattech', 'now')
        ->withValue('contacts', $table, 'now');

    $changed = infoTemplate()
        ->withFieldChanged(0, 'Company name', FieldType::Text)
        ->withFieldChanged(2, 'Contacts', FieldType::Table, ['Name', 'Phone'])
        ->withoutField(1)
        ->withFieldAdded('Stack', FieldType::LongText);
    $merged = $info->merged($changed);

    expect(infoKeys($merged))->toBe(['company', 'contacts', 'stack'])
        ->and($merged->field('company')->label)->toBe('Company name')
        ->and($merged->value($merged->field('company')))->toBe('Mattech')
        // The table keeps its own Email column and gets the new Phone column.
        ->and($merged->field('contacts')->columns)->toBe(['Name', 'Email', 'Phone'])
        ->and($merged->value($merged->field('contacts'))->columns)->toBe(['Name', 'Email', 'Phone'])
        ->and($merged->value($merged->field('contacts'))->rows[0]['cells'])->toBe(['Jan', '', '']);
});

it('keeps a field the template dropped while it holds something, and a filled field whose type changed', function () {
    $info = (new ProjectInfo)->merged(infoTemplate())->withValue('folders', ['~/a'], 'now');
    $template = infoTemplate()->withoutField(1)->withFieldChanged(0, 'Company', FieldType::List);

    $merged = $info->merged($template);
    expect(infoKeys($merged))->toBe(['company', 'contacts', 'folders'])
        ->and($merged->isLeftOver($merged->field('folders'), $template))->toBeTrue()
        // Company was empty, so it takes the new type.
        ->and($merged->field('company')->type)->toBe(FieldType::List);

    $filled = (new ProjectInfo)->merged(infoTemplate())->withValue('company', 'Mattech', 'now')->merged($template);
    expect($filled->field('company')->type)->toBe(FieldType::Text)
        // Cleared, the dropped field goes.
        ->and($merged->withValue('folders', [], 'now')->merged($template)->field('folders'))->toBeNull();
});

it('reads back what it stores', function () {
    [$table] = Table::withColumns(['Name', 'Email'])->withRows([['Name' => 'Jan', 'Email' => 'jan@example.com']]);
    $info = (new ProjectInfo)->merged(infoTemplate())->withValue('contacts', $table, 'now')->withValue('folders', ['~/a'], 'now');

    expect(ProjectInfo::fromStored(json_decode(json_encode($info->toStored()), true)))->toEqual($info);
});
