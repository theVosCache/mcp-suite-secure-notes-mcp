<?php

declare(strict_types=1);

namespace App\SecureNotes\Lifecycle;

use DateTimeZone;
use Illuminate\Console\Command;
use TheVosCache\McpSuite\Common\Setup\Setting;
use TheVosCache\McpSuite\Common\Setup\SetupDefinition;

/**
 * What `securenotes setup` asks: the time zone. The keyring, projects and spaces are made with their own commands and
 * the dashboard; no password or key is ever written to the .env.
 */
final class NotesSetup implements SetupDefinition
{
    public function settings(): array
    {
        return [
            new Setting(
                'SECURENOTES_TIMEZONE',
                'timezone',
                'Your time zone, for the times securenotes shows and reads (empty: the system zone)',
                default: '',
                check: fn (string $zone): ?string => $zone === '' || in_array($zone, DateTimeZone::listIdentifiers(), true)
                    ? null
                    : "'{$zone}' is not a time zone, such as Europe/Amsterdam.",
            ),
        ];
    }

    /**
     * Nothing to install: the first command or MCP call starts the service, and it keeps running (no launchd agent).
     */
    public function afterSetup(Command $command): bool
    {
        $command->info('The first command or MCP call starts the service.');

        return true;
    }

    /**
     * The service needs no settings of its own.
     */
    public function allowedBeforeSetup(): array
    {
        return ['serve:start', 'serve:stop'];
    }
}
