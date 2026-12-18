<?php

declare(strict_types=1);

namespace App\SecureNotes\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('project_info_update')]
#[Description('Change fields of the picked project\'s info, in two calls. First call it without `confirmation`: nothing is saved, it returns a preview (each field before and after) and a confirmation token. Show the preview to the user. Only after the user agrees, call it again with exactly the same `values` plus that `confirmation`; that sends exactly that change to the project viewer, where the user approves it (nothing is saved before that). `values` is an object of field key (or label) to value, see project_info: text and long text take a string, a list takes a list of strings, a table takes a list of rows (objects of column to value) that replace all of its rows, and null empties a field.')]
#[IsReadOnly(false)]
final class ProjectInfoUpdate extends NoteTool
{
    public function schema(JsonSchema $schema): array
    {
        return [
            'values' => $schema->object()->description('Field key to new value, such as {"company_name": "Mattech"}.')->required(),
            'confirmation' => $schema->string()->description('Leave this out to get a preview; nothing is changed then. To save, call again with the same `values` and the `confirmation` from that preview, after the user agreed to it. Valid once, for 10 minutes.'),
        ];
    }

    protected function method(): string
    {
        return 'project_info.update';
    }

    protected function passes(): array
    {
        return ['values', 'confirmation'];
    }
}
