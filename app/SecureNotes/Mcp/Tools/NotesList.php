<?php

declare(strict_types=1);

namespace App\SecureNotes\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('notes_list')]
#[Description('List the notes of the picked project or space, or of a linked space (id, title, folder, dates; no body). Optionally filter by folder or by text in the title. notes_index gives the same with a line about each note.')]
#[IsReadOnly]
final class NotesList extends NoteTool
{
    public function schema(JsonSchema $schema): array
    {
        return [
            'space' => $this->spaceArgument($schema),
            'folder' => $schema->string(),
            'query' => $schema->string()->description('Text in the title.'),
        ];
    }

    protected function method(): string
    {
        return 'notes.list';
    }

    protected function passes(): array
    {
        return ['space', 'folder', 'query'];
    }
}
