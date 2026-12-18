<?php

declare(strict_types=1);

namespace App\Commands;

use App\SecureNotes\Mcp\NotesMcpServer;
use Illuminate\Console\Command;
use Laravel\Mcp\Server\Transport\StdioTransport;

/**
 * The MCP server for one AI session, on stdio: the entry in a client's config (or a stdio upstream of mcp-gateway).
 * Nothing but the protocol goes to stdout.
 */
final class McpCommand extends Command
{
    protected $signature = 'mcp';

    protected $description = 'Run the MCP server for one AI session (stdio)';

    public function handle(): int
    {
        $transport = new StdioTransport;
        $server = $this->laravel->make(NotesMcpServer::class, ['transport' => $transport]);
        $server->start();
        $transport->run();

        return self::SUCCESS;
    }
}
