<?php

declare(strict_types=1);

namespace App\SecureNotes\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('notes_delete')]
#[Description('Delete a note the user asked to delete. Straight on a space it is gone at once and cannot be undone; through a project it only asks for the deletion, and the note stays, marked, until the user approves it.')]
#[IsReadOnly(false)]
#[IsDestructive]
final class NotesDelete extends NoteTool
{
    public function schema(JsonSchema $schema): array
    {
        return [
            'space' => $this->spaceArgument($schema),
            'id' => $schema->string()->required(),
        ];
    }

    protected function method(): string
    {
        return 'notes.delete';
    }

    protected function passes(): array
    {
        return ['space', 'id'];
    }
}
