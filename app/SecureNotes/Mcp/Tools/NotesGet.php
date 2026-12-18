<?php

declare(strict_types=1);

namespace App\SecureNotes\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('notes_get')]
#[Description('Get one note of the picked project or space (or a linked space), including its body or its table.')]
#[IsReadOnly]
final class NotesGet extends NoteTool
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
        return 'notes.get';
    }

    protected function passes(): array
    {
        return ['space', 'id'];
    }
}
