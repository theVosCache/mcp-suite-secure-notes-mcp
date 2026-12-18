<?php

declare(strict_types=1);

namespace App\SecureNotes\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('project_info')]
#[Description('Get the info of the picked project: its template and every field (key, label, type, value; a table as columns and rows), and the spaces linked to it.')]
#[IsReadOnly]
final class ProjectInfo extends NoteTool
{
    public function schema(JsonSchema $schema): array
    {
        return [

        ];
    }

    protected function method(): string
    {
        return 'project_info.get';
    }

    protected function passes(): array
    {
        return [];
    }
}
