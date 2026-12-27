<?php

declare(strict_types=1);

namespace App\SecureNotes\Tui\Viewer;

use App\SecureNotes\Tui\SafeTab;
use App\SecureNotes\Tui\ShownText;
use Closure;
use TheVosCache\McpSuite\Tui\Lock\LockScreen;
use TheVosCache\McpSuite\Tui\TabbedViewer;
use TheVosCache\McpSuite\Tui\TimingLog;

/**
 * The tabs of a container TUI (`securenotes project <name>`, `securenotes space <name>`), behind its lock screen. It
 * locks itself after the idle time; an AI call on its container counts as activity, as it does in the service.
 */
final class ViewerScreen
{
    /**
     * @param  Closure(Closure, ?string): mixed  $suspend  runs work on the normal terminal
     */
    public static function viewer(ViewerData $data, Closure $suspend, ?TimingLog $timing = null, int $idleLockSeconds = 1800): TabbedViewer
    {
        return new TabbedViewer(
            fn (): string => ShownText::clean($data->title()),
            fn (): array => SafeTab::around($data->isProject()
                ? [new OverviewTab($data), new NotesTab($data), new SpacesTab($data, $suspend), new ReviewTab($data), new IndexTab($data), new InfoTab($data), new SettingsTab($data, $suspend)]
                : [new OverviewTab($data), new NotesTab($data), new IndexTab($data)], $data->message),
            $data->message,
            $timing,
            new LockScreen(new ContainerLock($data, $idleLockSeconds), $data->message, $suspend, (int) config('securenotes.unlock_pause_ms') / 1000),
            $idleLockSeconds,
            $data->lastActivityAt(...),
            $data->codeTitle(...),
        );
    }
}
