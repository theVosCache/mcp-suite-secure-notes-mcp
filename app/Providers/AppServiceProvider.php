<?php

declare(strict_types=1);

namespace App\Providers;

use App\SecureNotes\Crypto\CryptoService;
use App\SecureNotes\Crypto\Unlock\Fido2\Fido2Cli;
use App\SecureNotes\Crypto\Unlock\Fido2\Fido2Runner;
use App\SecureNotes\Crypto\Unlock\PinHandover;
use App\SecureNotes\Lifecycle\NotesSetup;
use App\SecureNotes\Lifecycle\StopServiceAfterUpdate;
use App\SecureNotes\Mcp\McpSession;
use App\SecureNotes\Notes\ChangeConfirmations;
use App\SecureNotes\Projects\InfoRequests;
use App\SecureNotes\SecureNotes;
use App\SecureNotes\Server\Logs\CallLog;
use App\SecureNotes\Server\Logs\ServiceLog;
use App\SecureNotes\Server\SecureNotesService;
use App\SecureNotes\Server\ServiceState;
use Illuminate\Support\ServiceProvider;
use TheVosCache\McpSuite\Common\Home\HomeFolder;
use TheVosCache\McpSuite\Common\Setup\SetupDefinition;
use TheVosCache\McpSuite\Common\Tool;
use TheVosCache\McpSuite\Common\Update\AfterUpdate;
use TheVosCache\McpSuite\Service\Server\ServiceDefinition;

final class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->instance(Tool::class, SecureNotes::tool());
        $this->app->bind(SetupDefinition::class, NotesSetup::class);
        // self-update stops the service (which wipes every key), so the next call starts the new version.
        $this->app->bind(AfterUpdate::class, StopServiceAfterUpdate::class);
        // Security keys through the libfido2 command line tools; tests bind a fake (TestCase).
        $this->app->bind(Fido2Runner::class, Fido2Cli::class);
        // A PIN typed on the lock screen, handed to the key tool once.
        $this->app->singleton(PinHandover::class);

        $this->app->singleton(ServiceState::class, function (): ServiceState {
            $home = $this->app->make(HomeFolder::class);

            return new ServiceState(
                $home->path,
                new ServiceLog($home->in('log', 'securenotes.log')),
                new CallLog($home->in('log.jsonl')),
                $this->app->make(CryptoService::class),
                (int) config('securenotes.idle_lock_seconds'),
            );
        });
        // One `securenotes mcp` process is one AI session.
        $this->app->singleton(McpSession::class);
        // Preview tokens of project_info.update: in the service's memory only, hashes only.
        $this->app->singleton(ChangeConfirmations::class);
        // Project info changes an AI asked for, until the user approves them in the viewer: in memory only.
        $this->app->singleton(InfoRequests::class);
        $this->app->singleton(ServiceDefinition::class, fn (): SecureNotesService => new SecureNotesService(
            $this->app->make(ServiceState::class),
            (string) config('app.version'),
        ));
    }
}
