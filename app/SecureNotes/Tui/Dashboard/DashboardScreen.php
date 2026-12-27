<?php

declare(strict_types=1);

namespace App\SecureNotes\Tui\Dashboard;

use App\SecureNotes\Enums\ContainerKind;
use App\SecureNotes\Tui\Launch\Launcher;
use App\SecureNotes\Tui\SafeTab;
use Closure;
use TheVosCache\McpSuite\Tui\Lock\LockScreen;
use TheVosCache\McpSuite\Tui\TabbedViewer;
use TheVosCache\McpSuite\Tui\TimingLog;

/**
 * The tabs of `securenotes dashboard`, behind the keyring's screen lock.
 */
final class DashboardScreen
{
    /**
     * @param  Closure(Closure, ?string): mixed  $suspend
     */
    public static function viewer(DashboardData $data, Launcher $launcher, Closure $suspend, ?TimingLog $timing = null, int $idleLockSeconds = 1800): TabbedViewer
    {
        $data->tick();

        return new TabbedViewer(
            'securenotes dashboard',
            fn (): array => SafeTab::around([
                new OverviewTab($data, $launcher, $suspend),
                new ContainersTab($data, ContainerKind::Project, $launcher, $suspend),
                new ContainersTab($data, ContainerKind::Space, $launcher, $suspend),
                new AccessTab($data),
                new TemplatesTab($data),
                new SecurityTab($data),
            ], $data->message),
            $data->message,
            $timing,
            new LockScreen(new KeyringLock($data), $data->message, $suspend, (int) config('securenotes.unlock_pause_ms') / 1000),
            $idleLockSeconds,
        );
    }
}
