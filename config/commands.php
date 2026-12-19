<?php

declare(strict_types=1);

use Illuminate\Console\Scheduling\ScheduleFinishCommand;
use Illuminate\Console\Scheduling\ScheduleListCommand;
use Illuminate\Console\Scheduling\ScheduleRunCommand;
use Illuminate\Foundation\Console\VendorPublishCommand;
use Laravel\Mcp\Console\Commands\InspectorCommand;
use Laravel\Mcp\Console\Commands\MakeAppResourceCommand;
use Laravel\Mcp\Console\Commands\MakePromptCommand;
use Laravel\Mcp\Console\Commands\MakeResourceCommand;
use Laravel\Mcp\Console\Commands\MakeServerCommand;
use Laravel\Mcp\Console\Commands\MakeSkillCommand;
use Laravel\Mcp\Console\Commands\MakeToolCommand;
use Laravel\Mcp\Console\Commands\StartCommand;
use LaravelZero\Framework\Commands\StubPublishCommand;
use LaravelZero\Framework\Components\Updater\SelfUpdateCommand;
use NunoMaduro\LaravelConsoleSummary\SummaryCommand;
use Symfony\Component\Console\Command\DumpCompletionCommand;
use Symfony\Component\Console\Command\HelpCommand;
use TheVosCache\McpSuite\Service\Commands\ServiceInstallCommand;
use TheVosCache\McpSuite\Service\Commands\ServiceUninstallCommand;

$inPhar = Phar::running() !== '';

return [

    'default' => SummaryCommand::class,

    'paths' => [app_path('Commands')],

    'add' => [],

    // Hidden commands still run by name. The built PHAR also hides the generators and laravel/mcp's own commands, so
    // its list shows only securenotes's commands; a checkout lists them for development.
    'hidden' => [
        SummaryCommand::class,
        DumpCompletionCommand::class,
        HelpCommand::class,
        ScheduleRunCommand::class,
        ScheduleListCommand::class,
        ScheduleFinishCommand::class,
        VendorPublishCommand::class,
        StubPublishCommand::class,
        ...($inPhar ? [
            MakeServerCommand::class,
            MakeToolCommand::class,
            MakePromptCommand::class,
            MakeResourceCommand::class,
            MakeAppResourceCommand::class,
            MakeSkillCommand::class,
            InspectorCommand::class,
            StartCommand::class,
        ] : []),
    ],

    // The common package's self-update replaces Laravel Zero's own. No launchd agent: the first command or MCP call
    // starts the service and it keeps running (docs/secure-notes/plan/secure_notes.md in the workspace).
    'remove' => [
        SelfUpdateCommand::class,
        ServiceInstallCommand::class,
        ServiceUninstallCommand::class,
    ],

];
