<?php

declare(strict_types=1);

namespace App\SecureNotes;

use Phar;
use TheVosCache\McpSuite\Common\Install\HomebrewCask;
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
     * How to run this tool again (to start the service or a viewer): the PHAR, or php with the checkout's entry
     * script. In a Homebrew cask it is the link in `<prefix>/bin`: the PHAR's own path is gone after an upgrade.
     *
     * @return list<string>
     */
    public static function command(): array
    {
        $phar = Phar::running(false);

        return $phar !== '' ? [HomebrewCask::running()?->link() ?? $phar] : [PHP_BINARY, base_path(self::NAME)];
    }
}
