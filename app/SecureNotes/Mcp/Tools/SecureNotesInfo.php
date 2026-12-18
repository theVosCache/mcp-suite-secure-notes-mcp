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

#[Name('securenotes_info')]
#[Description('Which securenotes version runs, where its data lives, and the project or space this session picked.')]
#[IsReadOnly]
final class SecureNotesInfo extends Tool
{
    public function schema(JsonSchema $schema): array
    {
        return [];
    }

    public function handle(Request $request, McpSession $session): Response
    {
        try {
            $status = $session->call('status');
        } catch (RuntimeException $exception) {
            return Response::error('The securenotes service could not be reached: '.$exception->getMessage().' Tell the user.');
        }
        // Read after the status call: when that call met a restart, a pick by code is gone (the restart notice stays
        // for the next notes call).
        $picked = match (true) {
            $session->target === null => 'none (call target_use)',
            $session->target['via'] === 'token' => "{$session->target['kind']} {$session->target['slug']}, through your access token",
            default => "{$session->target['kind']} {$session->target['slug']}, through its viewer's code (while that viewer stays unlocked)",
        };

        return Response::text("securenotes {$status['version']} (service pid {$status['pid']}), data in {$status['home']}; this session's pick: {$picked}.");
    }
}
