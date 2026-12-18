<?php

declare(strict_types=1);

namespace App\SecureNotes\Mcp\Tools;

use App\SecureNotes\Mcp\McpSession;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use RuntimeException;

#[Name('targets_list')]
#[Description('List the user\'s projects and spaces: kind, slug, name, how each is protected, whether it is unlocked, whether its viewer is open and unlocked (viewer_unlocked: then the user can give you its code), whether you hold an access token for it (token), and the links between projects and spaces (read or write). Pick one with target_use.')]
#[IsReadOnly]
final class TargetsList extends Tool
{
    /** @var array<string, mixed>|null */
    protected ?array $meta = ['anthropic/alwaysLoad' => true];

    public function schema(JsonSchema $schema): array
    {
        return [];
    }

    public function handle(Request $request, McpSession $session): Response
    {
        try {
            $containers = $session->call('container.list')['containers'];
        } catch (RuntimeException $exception) {
            return Response::error('The securenotes service could not be reached: '.$exception->getMessage().' Tell the user.');
        }

        return Response::text((string) json_encode([
            'containers' => $containers,
            'how_to_pick' => 'target_use with the code the viewer shows at its top right: ask the user for it, never guess one. A locked viewer shows no code: ask the user to unlock it. By slug only for a project you hold an access token for (token: true).',
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }
}
