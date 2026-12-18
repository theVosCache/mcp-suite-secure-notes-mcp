<?php

declare(strict_types=1);

namespace App\SecureNotes\Mcp\Tools;

use App\SecureNotes\Mcp\McpSession;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;

/**
 * A tool on the session's project or space: one service call with the arguments the AI gave. The service knows the
 * session's pick; `space` names a linked space of the picked project.
 */
abstract class NoteTool extends Tool implements NeedsTarget
{
    use CallsService;

    /** The service method this tool calls. */
    abstract protected function method(): string;

    /**
     * The arguments it passes on.
     *
     * @return list<string>
     */
    abstract protected function passes(): array;

    public function handle(Request $request, McpSession $session): Response
    {
        return $this->callService($session, $this->method(), $this->arguments($request, $this->passes()));
    }

    /**
     * @return mixed the schema of the optional `space` argument
     */
    protected function spaceArgument(JsonSchema $schema): mixed
    {
        return $schema->string()->description('A space linked to the picked project (slug or name), to work there instead of on the project\'s own notes. Leave it out for the picked project or space itself.');
    }
}
