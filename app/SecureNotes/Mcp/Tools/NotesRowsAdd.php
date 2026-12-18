<?php

declare(strict_types=1);

namespace App\SecureNotes\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('notes_rows_add')]
#[Description('Add rows to a table note. Each row is an object of cells by column name; missing cells stay empty. Returns the ids of the new rows.')]
#[IsReadOnly(false)]
final class NotesRowsAdd extends NoteTool
{
    public function schema(JsonSchema $schema): array
    {
        return [
            'space' => $this->spaceArgument($schema),
            'id' => $schema->string()->required(),
            'rows' => $schema->array()->items($schema->object())->required(),
            'after_row_id' => $schema->string()->description('Insert after this row; default at the end.'),
            'expected_updated_at' => $schema->string(),
        ];
    }

    protected function method(): string
    {
        return 'notes.rows.add';
    }

    protected function passes(): array
    {
        return ['space', 'id', 'rows', 'after_row_id', 'expected_updated_at'];
    }
}
