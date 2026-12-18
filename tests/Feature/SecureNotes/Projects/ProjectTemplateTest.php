<?php

declare(strict_types=1);

use App\SecureNotes\Data\ProjectTemplate;
use App\SecureNotes\Data\TemplateField;
use App\SecureNotes\Enums\FieldType;

it('makes field keys from labels, unique, and keeps them when the label changes', function () {
    $template = (new ProjectTemplate('t', 'T'))
        ->withFieldAdded('Toggl bookings', FieldType::Table, ['Kind', 'Task'])
        ->withFieldAdded('Company name', FieldType::Text);

    expect(array_map(fn (TemplateField $field): string => $field->key, $template->fields))->toBe(['toggl_bookings', 'company_name']);

    $renamed = $template->withFieldChanged(0, 'Bookings', FieldType::Table, ['Kind', 'Task', 'ID']);
    expect($renamed->fields[0])->key->toBe('toggl_bookings')->label->toBe('Bookings')->columns->toBe(['Kind', 'Task', 'ID']);

    // A label used before, removed and added again, gets a free key.
    $again = $renamed->withFieldAdded('Toggl bookings', FieldType::List);
    expect($again->fields[2]->key)->toBe('toggl_bookings_2');
});

it('adds a field after another one, moves and removes fields', function () {
    $template = (new ProjectTemplate('t', 'T'))
        ->withFieldAdded('A', FieldType::Text)
        ->withFieldAdded('C', FieldType::Text)
        ->withFieldAdded('B', FieldType::Text, after: 0);

    $labels = fn (ProjectTemplate $t): array => array_map(fn (TemplateField $field): string => $field->label, $t->fields);
    expect($labels($template))->toBe(['A', 'B', 'C'])
        ->and($labels($template->withFieldMoved(2, -1)))->toBe(['A', 'C', 'B'])
        ->and($labels($template->withFieldMoved(0, -1)))->toBe(['A', 'B', 'C'])
        ->and($labels($template->withoutField(1)))->toBe(['A', 'C']);
});

it('refuses bad fields and templates', function (Closure $make, string $message) {
    expect($make)->toThrow(InvalidArgumentException::class, $message);
})->with([
    'empty name' => [fn () => new ProjectTemplate('t', ' '), 'needs a name'],
    'bad slug' => [fn () => new ProjectTemplate('T T', 'T'), 'lowercase letters'],
    'same label twice' => [fn () => (new ProjectTemplate('t', 'T'))->withFieldAdded('Name', FieldType::Text)->withFieldAdded('name', FieldType::List), 'same name'],
    'table without columns' => [fn () => (new ProjectTemplate('t', 'T'))->withFieldAdded('People', FieldType::Table), 'at least one column'],
    'table with a repeated column' => [fn () => (new ProjectTemplate('t', 'T'))->withFieldAdded('People', FieldType::Table, ['Name', 'name']), 'appears twice'],
    'columns on a text field' => [fn () => new TemplateField('x', 'X', FieldType::Text, ['A']), 'Only a table'],
    'empty field name' => [fn () => (new ProjectTemplate('t', 'T'))->withFieldAdded('  ', FieldType::Text), 'needs a name'],
]);

it('reads back what it writes', function () {
    $template = (new ProjectTemplate('dnd', 'D&D', 'Campaigns.', noteFolders: ['sessions'], links: ['lore']))
        ->withFieldAdded('Party', FieldType::Table, ['Player', 'Character']);

    expect(ProjectTemplate::fromArray($template->toArray()))->toEqual($template);
});
