<?php

declare(strict_types=1);

namespace App\SecureNotes\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('notes_row_update')]
#[Description('Change cells of one row of a table note, by row id (from notes_get). Only the given cells change.')]
#[IsReadOnly(false)]
final class NotesRowUpdate extends NoteTool
{
    public function schema(JsonSchema $schema): array
    {
        return [
            'space' => $this->spaceArgument($schema),
            'id' => $schema->string()->required(),
            'row_id' => $schema->string()->required(),
            'cells' => $schema->object()->description('Cells by column name.')->required(),
            'expected_updated_at' => $schema->string(),
        ];
    }

    protected function method(): string
    {
        return 'notes.row.update';
    }

    protected function passes(): array
    {
        return ['space', 'id', 'row_id', 'cells', 'expected_updated_at'];
    }
}
