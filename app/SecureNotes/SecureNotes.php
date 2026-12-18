<?php

declare(strict_types=1);

namespace App\SecureNotes;

use Phar;
use TheVosCache\McpSuite\Common\Tool;

/**
 * Who this tool is, for the shared packages: the command name, the home folder (~/.securenotes), the settings
 * prefix (SECURENOTES_) and where its releases come from.
 */
final class SecureNotes
{
    public const string NAME = 'securenotes';

    public static function tool(): Tool
    {
        return new Tool(
            self::NAME,
            displayName: 'SecureNotesMcp',
            repository: 'theVosCache/mcp-suite-secure-notes-mcp',
            asset: self::NAME,
        );
    }

    /**
     * How to run this tool again (to start the service): the PHAR, or php with the checkout's entry script.
     *
     * @return list<string>
     */
    public static function command(): array
    {
        $phar = Phar::running(false);

        return $phar !== '' ? [$phar] : [PHP_BINARY, base_path(self::NAME)];
    }
}
