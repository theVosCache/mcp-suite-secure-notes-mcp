<?php

declare(strict_types=1);

namespace App\Providers;

use App\SecureNotes;
use App\Setup\NotesSetup;
use App\Unlock\Fido2\Fido2Cli;
use App\Unlock\Fido2\Fido2Runner;
use App\Unlock\PinHandover;
use Illuminate\Support\ServiceProvider;
use TheVosCache\McpSuite\Common\Setup\SetupDefinition;
use TheVosCache\McpSuite\Common\Tool;

final class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->instance(Tool::class, SecureNotes::tool());
        $this->app->bind(SetupDefinition::class, NotesSetup::class);
        // Security keys through the libfido2 command line tools; tests bind a fake (TestCase).
        $this->app->bind(Fido2Runner::class, Fido2Cli::class);
        // A PIN typed on the lock screen, handed to the key tool once.
        $this->app->singleton(PinHandover::class);
    }
}
