<?php

declare(strict_types=1);

namespace App\SecureNotes\Tui\Viewer;

use TheVosCache\McpSuite\Tui\TabbedViewer;
use TheVosCache\McpSuite\Tui\TimingLog;

/**
 * The tabs of a container TUI (`securenotes project <name>`, `securenotes space <name>`), behind its lock screen.
 */
final class ViewerScreen
{
    public static function viewer(ViewerData $data, ?TimingLog $timing = null): TabbedViewer
    {
        return new TabbedViewer(
            fn (): string => 'SecureNotesMcp · '.$data->kind.' '.$data->name(),
            fn (): array => $data->isProject()
                ? [new OverviewTab($data), new NotesTab($data), new SpacesTab($data), new ReviewTab($data), new InfoTab($data)]
                : [new OverviewTab($data), new NotesTab($data)],
            $data->message,
            $timing,
            new ContainerGate($data),
            rightTitle: $data->codeTitle(...),
        );
    }
}
