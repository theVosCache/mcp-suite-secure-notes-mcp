<?php

declare(strict_types=1);

namespace App\SecureNotes\Tui\Viewer;

use App\SecureNotes\Tui\Format;
use Illuminate\Support\Facades\Date;
use PhpTui\Term\Event\CharKeyEvent;
use PhpTui\Term\Event\CodedKeyEvent;
use PhpTui\Term\KeyCode;
use PhpTui\Tui\Extension\Core\Widget\Buffer\BufferContext;
use PhpTui\Tui\Extension\Core\Widget\BufferWidget;
use PhpTui\Tui\Extension\Core\Widget\GridWidget;
use PhpTui\Tui\Extension\Core\Widget\ParagraphWidget;
use PhpTui\Tui\Layout\Constraint;
use PhpTui\Tui\Text\Line;
use PhpTui\Tui\Text\Span;
use PhpTui\Tui\Widget\Direction;
use PhpTui\Tui\Widget\Widget;
use TheVosCache\McpSuite\Common\Time\LocalTime;
use TheVosCache\McpSuite\Tui\MarkdownRenderer;
use TheVosCache\McpSuite\Tui\ScrollablePreview;
use TheVosCache\McpSuite\Tui\Tab;
use TheVosCache\McpSuite\Tui\Theme;
use TheVosCache\McpSuite\Tui\TickResult;

/**
 * The container at a glance: what it is, who reaches it (the code, the AI sessions that use it, access tokens) and what
 * AIs did in it; for a project also its project info, next to that. Here the user hides the code (h), makes a new one (c)
 * and drops a session (d); both ask for the key a second time when sessions would be cut off.
 */
final class OverviewTab implements Tab
{
    private int $seen = -1;

    private int $selected = 0;

    /** The key pressed once that waits for its second press to confirm (c or d). */
    private ?string $armed = null;

    /** The AI session the first d named: the second d drops that one, wherever the list moved it. */
    private ?string $armedSession = null;

    /** The code that was live when a key was armed: a new code (a lock, a reconnect, a renew) cancels the confirm. */
    private ?string $armedCode = null;

    private readonly ScrollablePreview $info;

    public function __construct(private readonly ViewerData $data)
    {
        $this->info = new ScrollablePreview;
    }

    public function title(): string
    {
        return 'Overview';
    }

    public function build(): Widget
    {
        $left = $this->left();
        if (! $this->data->isProject()) {
            return $left;
        }

        return GridWidget::default()
            ->direction(Direction::Horizontal)
            ->constraints(Constraint::percentage(45), Constraint::percentage(55))
            ->widgets($left, $this->info->widget(
                function (int $total, int $height, int $scroll): string {
                    $position = ScrollablePreview::position($total, $height, $scroll);

                    return 'Project info'.($position === '' ? '' : ' · '.$position);
                },
                'info',
                (string) $this->data->version,
                fn (int $width): array => (new InfoView)->all($this->data->info, $width),
            ));
    }

    /**
     * Three panes, as high as their text needs at this width; the AI activity gets the rest.
     */
    private function left(): Widget
    {
        return BufferWidget::new(function (BufferContext $context): void {
            $width = max(1, $context->area->width - 4);
            $text = new MarkdownRenderer;
            $summary = $text->plain(implode("\n", $this->summary()), $width);
            $access = array_merge(...array_map(fn (string $line): array => $text->plain($line, $width), $this->access()));
            // The activity keeps two lines at least.
            $room = max(3, $context->area->height - count($summary) - 2 - 4);

            $context->draw(GridWidget::default()
                ->direction(Direction::Vertical)
                ->constraints(Constraint::length(count($summary) + 2), Constraint::length(min(count($access) + 2, $room)), Constraint::min(3))
                ->widgets(
                    Theme::pane($this->data->name(), ParagraphWidget::fromLines(...$summary)),
                    Theme::pane('AI access', ParagraphWidget::fromLines(...$access)),
                    Theme::pane('AI activity in this session', ParagraphWidget::fromLines(...$this->activity($width))),
                ));
        });
    }

    /**
     * @return list<string>
     */
    private function summary(): array
    {
        $lines = [
            $this->data->title()." ({$this->data->slug})",
            'Protection: '.Format::protection($this->data->protection()),
            'Notes: '.count($this->data->notes()),
        ];
        if (! $this->data->isProject()) {
            return [...$lines, 'Linked projects: '.($this->data->linkedProjects === [] ? 'none' : implode(', ', $this->data->linkedProjects))];
        }
        $spaces = array_map(fn (array $space): string => "{$space['name']} ({$space['mode']}".($space['locked'] ? ', locked' : '').')', $this->data->spaces());

        return [
            ...$lines,
            'Review: '.count($this->data->review).' waiting',
            'Template: '.($this->data->info['template']['name'] ?? 'none'),
            'Linked spaces: '.($spaces === [] ? 'none' : implode(', ', $spaces)),
        ];
    }

    /**
     * @return non-empty-list<string>
     */
    private function access(): array
    {
        if ($this->data->unlocker->code === null) {
            $lines = ['There is no code'.($this->data->isLocked() && $this->data->isEncrypted() ? ' while it is locked.' : ': press c to make one.')];
        } else {
            $lines = [$this->data->codeHidden
                ? 'The code is hidden (h shows it).'
                : 'Give an AI the code at the top right to let it in.'];
            $lines[] = 'AI sessions using this viewer\'s code'.($this->data->sessions === [] ? ': none' : '');
        }
        foreach ($this->data->sessions as $i => $session) {
            $mark = $i === $this->selected ? '▸ ' : '  ';
            $lines[] = "{$mark}{$session['client']} (says so itself) · since ".$this->time($session['since'], 'H:i').' · last call '.$this->time($session['last_call'], 'H:i');
        }
        foreach ($this->data->tokens as $token) {
            $lines[] = "Access token: {$token['client']} (says so itself), until ".$this->time($token['until'], 'Y-m-d H:i');
        }

        return $lines;
    }

    /**
     * @return non-empty-list<Line>
     */
    private function activity(int $width): array
    {
        if ($this->data->calls === []) {
            return [Line::fromSpan(Span::styled('No calls yet.', Theme::muted()))];
        }

        return array_map(function (array $call) use ($width): Line {
            $who = $call['binding'] === null ? 'access token' : $this->data->clients[$call['binding']] ?? 'an AI';
            $ok = $call['outcome'] === 'ok';

            return Line::fromSpans(
                Span::fromString($this->time($call['time'], 'H:i:s').'  '),
                Span::styled($ok ? 'ok    ' : 'failed', $ok ? Theme::muted() : Theme::danger()),
                // After the time and the outcome, cut to what is left of the line.
                Span::fromString(mb_strimwidth("  {$who}  {$call['tool']}".($ok ? '' : " ({$call['outcome']})"), 0, max(2, $width - 16), '…')),
            );
        }, $this->data->calls);
    }

    private function time(string $moment, string $format): string
    {
        return LocalTime::format(Date::parse($moment), $format);
    }

    public function handle(object $event): void
    {
        $this->data->activity();
        if ($this->info->wheel($event)) {
            return;
        }
        $count = count($this->data->sessions);
        $this->selected = min($this->selected, max(0, $count - 1));
        if ($event instanceof CodedKeyEvent) {
            $this->armed = null;
            match ($event->code) {
                KeyCode::Up => $this->selected = max(0, $this->selected - 1),
                KeyCode::Down => $this->selected = min(max(0, $count - 1), $this->selected + 1),
                KeyCode::PageUp => $this->info->page(-1),
                KeyCode::PageDown => $this->info->page(1),
                KeyCode::Home => $this->info->top(),
                KeyCode::End => $this->info->bottom(),
                default => null,
            };

            return;
        }
        if (! $event instanceof CharKeyEvent) {
            return;
        }
        $key = strtolower($event->char);
        $armed = $this->armedCode === $this->data->unlocker->codeId ? $this->armed : null;
        $this->armed = null;
        $this->armedCode = $this->data->unlocker->codeId;
        if ($key === 'h') {
            $this->data->toggleCode();
        }
        if ($key === 'c') {
            if ($count > 0 && $armed !== 'c') {
                $this->armed = 'c';
                $this->data->message->set("Press c again for a new code: the {$count} AI session(s) using this one lose their access.");

                return;
            }
            $this->data->renewCode();
        }
        if ($key === 'd' && $armed === 'd') {
            $named = $this->armedSession;
            $this->armedSession = null;
            $session = collect($this->data->sessions)->firstWhere('id', $named);
            if ($session === null) {
                $this->data->message->set('That AI session already left; nothing was dropped.');

                return;
            }
            $this->data->dropSession((string) $session['id']);

            return;
        }
        if ($key === 'd' && $count > 0) {
            $session = $this->data->sessions[$this->selected];
            $this->armed = 'd';
            $this->armedSession = (string) $session['id'];
            $this->data->message->set("Press d again to drop {$session['client']}: it no longer reaches this container.");
        }
    }

    public function isEditing(): bool
    {
        return false;
    }

    public function hint(): string
    {
        return 'h hides the code, c makes a new one. Up/Down select an AI session, d drops it.'.($this->data->isProject() ? ' PgUp/PgDn scroll the project info.' : '');
    }

    public function tick(): TickResult
    {
        $this->data->tick();
        if ($this->seen !== $this->data->version) {
            $this->seen = $this->data->version;

            return TickResult::Redraw;
        }

        return TickResult::Idle;
    }
}
