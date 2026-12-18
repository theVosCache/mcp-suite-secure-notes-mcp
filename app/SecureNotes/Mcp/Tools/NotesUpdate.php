<?php

declare(strict_types=1);

namespace App\SecureNotes\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('notes_update')]
#[Description('Change the title, folder or summary of a note, the body of a markdown note, or the columns of a table (add, rename, remove; renames first). Only the given fields change; pass an empty folder to move the note out of its folder. Table rows change with notes_rows_add, notes_row_update and notes_rows_delete. Pass expected_updated_at (the updated_at you read) to refuse the change if someone else changed the note in the meantime.')]
#[IsReadOnly(false)]
final class NotesUpdate extends NoteTool
{
    public function schema(JsonSchema $schema): array
    {
        return [
            'space' => $this->spaceArgument($schema),
            'id' => $schema->string()->required(),
            'expected_updated_at' => $schema->string()->description('The updated_at of the note as you read it.'),
            'title' => $schema->string(),
            'folder' => $schema->string(),
            'summary' => $schema->string()->description('The TLDR shown in notes_index. Update it when the change alters what the note is about.'),
            'body' => $schema->string()->description('Markdown notes only.'),
            'add_columns' => $schema->array()->items($schema->string())->description('Tables only: new columns, added at the end with empty cells.'),
            'rename_columns' => $schema->object()->description('Tables only: {"old name": "new name"}.'),
            'remove_columns' => $schema->array()->items($schema->string())->description('Tables only: columns to remove, with their cells.'),
        ];
    }

    protected function method(): string
    {
        return 'notes.update';
    }

    protected function passes(): array
    {
        return ['space', 'id', 'expected_updated_at', 'title', 'folder', 'summary', 'body', 'add_columns', 'rename_columns', 'remove_columns'];
    }
}
