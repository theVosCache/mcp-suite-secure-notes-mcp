<?php

declare(strict_types=1);

namespace App\SecureNotes\Tui\Dashboard;

use App\SecureNotes\Tui\Launch\Launcher;
use Closure;
use RuntimeException;

/**
 * Opens a project or space in its own viewer from a dashboard tab. The dashboard hands over nothing: the viewer asks
 * for the password on its own lock screen.
 *
 * @property-read DashboardData $dashboard
 * @property-read Launcher $launcher
 * @property-read Closure $suspend
 */
trait OpensViewers
{
    /**
     * @param  array<string, mixed>|null  $container  as container.list gives it
     */
    private function openViewer(?array $container): void
    {
        if ($container === null) {
            return;
        }
        try {
            $this->dashboard->message->set($this->launcher->open($container, $this->suspend));
        } catch (RuntimeException $problem) {
            $this->dashboard->message->set($problem->getMessage(), true);
        }
        $this->dashboard->reload();
    }
}
