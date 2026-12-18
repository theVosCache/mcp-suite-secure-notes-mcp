<?php

declare(strict_types=1);

namespace App\SecureNotes\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('notes_rows_delete')]
#[Description('Delete rows of a table note, by row id. This cannot be undone.')]
#[IsReadOnly(false)]
#[IsDestructive]
final class NotesRowsDelete extends NoteTool
{
    public function schema(JsonSchema $schema): array
    {
        return [
            'space' => $this->spaceArgument($schema),
            'id' => $schema->string()->required(),
            'row_ids' => $schema->array()->items($schema->string())->required(),
            'expected_updated_at' => $schema->string(),
        ];
    }

    protected function method(): string
    {
        return 'notes.rows.delete';
    }

    protected function passes(): array
    {
        return ['space', 'id', 'row_ids', 'expected_updated_at'];
    }
}
