<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Mcp\McpSession;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('targets_list')]
#[Description('List the user\'s projects and spaces: kind, slug, name, how each is protected, whether it is unlocked now and whether its TUI is open, and the links between projects and spaces (read or write). Pick one with target_use.')]
#[IsReadOnly]
final class TargetsList extends Tool
{
    use CallsService;

    /** @var array<string, mixed>|null */
    protected ?array $meta = ['anthropic/alwaysLoad' => true];

    public function schema(JsonSchema $schema): array
    {
        return [];
    }

    public function handle(Request $request, McpSession $session): Response
    {
        return $this->callService($session, 'container.list', [], false);
    }
}
