<?php

declare(strict_types=1);

namespace App\SecureNotes\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('notes_create')]
#[Description('Create a note in the picked project or space (or a write-linked space): markdown text (format "markdown", the default) or a table of text cells (format "table"). Title and summary are always required: the summary is the one or two lines other AIs read in notes_index to decide whether to fetch the note. A markdown note needs a body; a table needs columns and may start with rows. Suggest a note to the user in the chat before you write it. Through a project it waits for the user\'s review.')]
#[IsReadOnly(false)]
final class NotesCreate extends NoteTool
{
    public function schema(JsonSchema $schema): array
    {
        return [
            'space' => $this->spaceArgument($schema),
            'format' => $schema->string()->enum(['markdown', 'table'])->description('markdown (default) or table.'),
            'title' => $schema->string()->required(),
            'summary' => $schema->string()->description('A TLDR: one or two lines saying what the note holds, shown in notes_index.')->required(),
            'folder' => $schema->string()->description('Optional folder path such as "decisions/2026".'),
            'body' => $schema->string()->description('Markdown notes: the note itself, in markdown. Required for markdown.'),
            'columns' => $schema->array()->items($schema->string())->description('Tables: the column names, 1 to 30. Required for a table.'),
            'rows' => $schema->array()->items($schema->object())->description('Tables: optional first rows, each an object of cells by column name. Cells are text.'),
        ];
    }

    protected function method(): string
    {
        return 'notes.create';
    }

    protected function passes(): array
    {
        return ['space', 'format', 'title', 'summary', 'folder', 'body', 'columns', 'rows'];
    }
}
