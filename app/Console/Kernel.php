<?php

declare(strict_types=1);

namespace App\Console;

use LaravelZero\Framework\Kernel as BaseKernel;
use TheVosCache\McpSuite\Common\Console\GuardsSetup;

/**
 * Laravel Zero's kernel, refusing every command until `securenotes setup` ran (except setup, list, help, build and
 * self-update). The refusal goes to stderr: the stdout of `mcp-gateway mcp` is the MCP protocol.
 */
final class Kernel extends BaseKernel
{
    use GuardsSetup;
}
