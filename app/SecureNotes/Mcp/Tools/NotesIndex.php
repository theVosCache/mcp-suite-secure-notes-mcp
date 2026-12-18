<?php

declare(strict_types=1);

namespace App\SecureNotes\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('notes_index')]
#[Description('Start here: an index of every note of the picked project or space in one call. Each note has its id, path and one or two lines about what it holds (its summary, or the start of its text when it has none: summary_is_excerpt). For a project it also lists every linked space with its notes (and whether you may write there: mode; a locked space without notes). A note an AI wrote through a project that the user has not approved yet carries `unreviewed` and `written_by`: confirm with the user before relying on it. Then fetch only the notes you need with notes_get. Optionally only one folder.')]
#[IsReadOnly]
final class NotesIndex extends NoteTool
{
    public function schema(JsonSchema $schema): array
    {
        return [
            'folder' => $schema->string()->description('Only this folder (and its subfolders).'),
        ];
    }

    protected function method(): string
    {
        return 'notes.index';
    }

    protected function passes(): array
    {
        return ['folder'];
    }
}
