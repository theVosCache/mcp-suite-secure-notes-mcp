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
     * Three panes. The AI access comes first when there is little room: who can reach the notes must not fall off. The
     * activity keeps a line at least, and the summary gets the rest, up to what its text needs.
     */
    private function left(): Widget
    {
        return BufferWidget::new(function (BufferContext $context): void {
            $width = max(1, $context->area->width - 4);
            $height = $context->area->height;
            $summary = (new MarkdownRenderer)->plain(implode("\n", $this->summary()), $width);
            $access = $this->access($width, max(1, $height - 3 - min(count($summary) + 2, 5) - 2));
            $summaryHeight = max(3, min(count($summary) + 2, $height - 3 - count($access) - 2));

            $context->draw(GridWidget::default()
                ->direction(Direction::Vertical)
                ->constraints(Constraint::length($summaryHeight), Constraint::length(count($access) + 2), Constraint::min(0))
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
     * The code, the AI sessions and the access tokens, in at most $room lines. What explains goes first when it does not
     * fit, then the tokens; of the sessions the selected one always shows.
     *
     * @return list<Line>
     */
    private function access(int $width, int $room): array
    {
        $text = new MarkdownRenderer;
        $plain = fn (string $line): array => $text->plain($line, $width);
        $code = $plain(match (true) {
            $this->data->unlocker->code !== null => $this->data->codeHidden ? 'The code is hidden (h shows it).' : 'Give an AI the code at the top right to let it in.',
            $this->data->isLocked() && $this->data->isEncrypted() => 'There is no code while it is locked.',
            default => 'There is no code: press c to make one.',
        });
        $tokens = array_merge(...array_map(fn (array $token): array => $plain("Access token: {$token['client']} (says so itself), until ".$this->time($token['until'], 'Y-m-d H:i')), $this->data->tokens));
        $tokenCount = Format::count(count($this->data->tokens), 'access token');
        $count = count($this->data->sessions);
        if ($count === 0) {
            $none = $this->data->unlocker->code === null ? [] : $plain("AI sessions using this viewer's code: none");
            $lines = [...$code, ...$none, ...$tokens];

            return count($lines) <= $room ? $lines : array_slice([...$plain("{$tokenCount}, no AI sessions"), ...$tokens], 0, $room);
        }

        // A session can leave while it is selected.
        $this->selected = max(0, min($this->selected, $count - 1));
        $sessions = array_map(fn (int $row): Line => Line::fromString($this->session($row, $width)), array_keys($this->data->sessions));
        $head = $plain($width < 48 ? "AI sessions (self-named): {$count}" : "AI sessions using this viewer's code: {$count}");
        $lines = [...$head, ...$sessions, ...$tokens];
        if (count($lines) <= $room) {
            return count($code) + count($lines) <= $room ? [...$code, ...$lines] : $lines;
        }

        // Not everything fits: the tokens become a count, and the sessions around the selected one show.
        $head = $tokens === [] ? $head : $plain(Format::count($count, 'AI session')." · {$tokenCount}");
        $shown = max(1, $room - count($head));

        return [...$head, ...array_slice($sessions, max(0, $this->selected - $shown + 1), $shown)];
    }

    /**
     * An AI session on one line: its name is cut, never its times, for two sessions can have the same name.
     */
    private function session(int $row, int $width): string
    {
        $session = $this->data->sessions[$row];
        [$since, $last] = [$this->time($session['since'], 'H:i'), $this->time($session['last_call'], 'H:i')];
        $times = match (true) {
            $width < 48 => " {$since} last {$last}",
            $width < 64 => " (says so itself) {$since} last {$last}",
            default => " (says so itself) · since {$since} · last call {$last}",
        };

        return ($row === $this->selected ? '▸ ' : '  ').mb_strimwidth($session['client'], 0, max(4, $width - 2 - mb_strwidth($times)), '…').$times;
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
                Span::fromString(mb_strimwidth("  {$call['tool']}".($ok ? '' : " ({$call['outcome']})")."  {$who}", 0, max(2, $width - 16), '…')),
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
            $this->data->message->set("Press d again to drop {$session['client']} (since ".$this->time($session['since'], 'H:i').'): it no longer reaches this container.');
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
