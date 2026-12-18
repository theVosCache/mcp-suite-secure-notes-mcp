<?php

declare(strict_types=1);

namespace App\SecureNotes\Mcp;

use App\SecureNotes\Mcp\Tools\NeedsTarget;
use Laravel\Mcp\Server\Contracts\Method;
use Laravel\Mcp\Server\Pagination\CursorPaginator;
use Laravel\Mcp\Server\ServerContext;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Transport\JsonRpcRequest;
use Laravel\Mcp\Transport\JsonRpcResponse;

/**
 * tools/list for this session: the pick tools always, the notes tools only once a project or space is picked
 * (decision 8). A notes tool called anyway (by a client that never lists again) answers with what to pick from.
 */
final readonly class SessionListTools implements Method
{
    public function __construct(private McpSession $session) {}

    public function handle(JsonRpcRequest $request, ServerContext $context): JsonRpcResponse
    {
        $request->validate([
            'cursor' => ['nullable', 'string'],
            'per_page' => ['nullable', 'integer:strict', 'min:1'],
        ]);
        $tools = $context->tools()
            ->filter(fn (Tool $tool): bool => ! $tool instanceof NeedsTarget || $this->session->target !== null)
            ->values();

        $paginator = new CursorPaginator(
            items: $tools,
            perPage: $context->perPage($request->get('per_page')),
            cursor: $request->cursor(),
        );

        return JsonRpcResponse::result($request->id, $paginator->paginate('tools'));
    }
}
