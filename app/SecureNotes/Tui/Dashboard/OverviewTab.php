<?php

declare(strict_types=1);

namespace App\SecureNotes\Tui\Dashboard;

use App\SecureNotes\Data\KeyringConfig;
use App\SecureNotes\Enums\Protection;
use App\SecureNotes\Tui\Format;
use App\SecureNotes\Tui\Launch\Launcher;
use Closure;
use PhpTui\Term\Event\CharKeyEvent;
use PhpTui\Term\Event\CodedKeyEvent;
use PhpTui\Term\KeyCode;
use PhpTui\Term\KeyModifiers;
use PhpTui\Tui\Extension\Core\Widget\GridWidget;
use PhpTui\Tui\Extension\Core\Widget\List\ListItem;
use PhpTui\Tui\Extension\Core\Widget\List\ListState;
use PhpTui\Tui\Extension\Core\Widget\ListWidget;
use PhpTui\Tui\Layout\Constraint;
use PhpTui\Tui\Text\Line;
use PhpTui\Tui\Text\Span;
use PhpTui\Tui\Text\Text;
use PhpTui\Tui\Widget\Direction;
use PhpTui\Tui\Widget\Widget;
use TheVosCache\McpSuite\Tui\Tab;
use TheVosCache\McpSuite\Tui\Theme;
use TheVosCache\McpSuite\Tui\TickResult;
use Throwable;

/**
 * The keyring at a glance, the projects and spaces side by side, and below them what changed last (as mdvrc's).
 * Left/Right picks one of the three lists, Up/Down selects, o or Enter opens the selection in a viewer.
 */
final class OverviewTab implements Tab
{
    use OpensViewers;

    private const int PROJECTS = 0;

    private const int SPACES = 1;

    private const int RECENT = 2;

    private const int RECENT_SHOWN = 50;

    private int $pane = self::PROJECTS;

    /** @var array<int, int> the selected row per list */
    private array $selected = [self::PROJECTS => 0, self::SPACES => 0, self::RECENT => 0];

    private int $seen = -1;

    /**
     * @param  Closure(Closure, ?string): mixed  $suspend  runs work on the normal terminal (a viewer opened here)
     */
    public function __construct(private readonly DashboardData $dashboard, private readonly Launcher $launcher, private readonly Closure $suspend) {}

    public function title(): string
    {
        return 'Overview';
    }

    public function build(): Widget
    {
        return GridWidget::default()
            ->direction(Direction::Vertical)
            ->constraints(Constraint::length(7), Constraint::percentage(50), Constraint::min(4))
            ->widgets(
                Theme::pane('securenotes', Theme::text($this->summary())),
                GridWidget::default()
                    ->direction(Direction::Horizontal)
                    ->constraints(Constraint::percentage(50), Constraint::percentage(50))
                    ->widgets(
                        Theme::pane($this->paneTitle(self::PROJECTS, 'Projects ('.Format::OPEN.' open in a viewer)'), $this->containers(self::PROJECTS, 'project')),
                        Theme::pane($this->paneTitle(self::SPACES, 'Spaces'), $this->containers(self::SPACES, 'space')),
                    ),
                Theme::pane($this->paneTitle(self::RECENT, 'Recent activity'), $this->recent()),
            );
    }

    public function handle(object $event): void
    {
        if ($event instanceof CharKeyEvent && $event->char === 'o' && ($event->modifiers & KeyModifiers::CONTROL) === 0) {
            $this->openViewer($this->current());

            return;
        }
        if (! $event instanceof CodedKeyEvent) {
            return;
        }
        $last = max(0, count($this->rows($this->pane)) - 1);
        match ($event->code) {
            KeyCode::Left => $this->pane = ($this->pane + 2) % 3,
            KeyCode::Right => $this->pane = ($this->pane + 1) % 3,
            KeyCode::Up => $this->selected[$this->pane] = max(0, $this->selected[$this->pane] - 1),
            KeyCode::Down => $this->selected[$this->pane] = min($last, $this->selected[$this->pane] + 1),
            KeyCode::Home => $this->selected[$this->pane] = 0,
            KeyCode::End => $this->selected[$this->pane] = $last,
            KeyCode::Enter => $this->openViewer($this->current()),
            default => null,
        };
    }

    public function isEditing(): bool
    {
        return false;
    }

    public function hint(): string
    {
        return 'Left/Right picks a list, Up/Down selects, o or Enter opens it in a viewer. Tab switches to Projects, Spaces, Access, Templates and Security.';
    }

    public function tick(): TickResult
    {
        $this->dashboard->tick();
        if ($this->seen === $this->dashboard->version) {
            return TickResult::Idle;
        }
        $this->seen = $this->dashboard->version;

        return TickResult::Redraw;
    }

    private function summary(): string
    {
        $projects = $this->dashboard->projects();
        $spaces = $this->dashboard->spaces();
        $requests = count($this->dashboard->access['requests'] ?? []);

        return implode("\n", [
            $this->keyring(),
            'Projects: '.$this->byProtection($projects),
            'Spaces: '.$this->byProtection($spaces),
            'Open in a viewer now: '.count(array_filter([...$projects, ...$spaces], fn (array $container): bool => $container['tui'])),
            sprintf(
                'Access: %s, %s active.',
                match ($requests) {
                    0 => 'no requests waiting',
                    1 => '1 request waits for you (Access tab)',
                    default => "{$requests} requests wait for you (Access tab)",
                },
                Format::count(count($this->dashboard->access['tokens'] ?? []), 'token'),
            ),
        ]);
    }

    private function keyring(): string
    {
        if ($this->dashboard->keyring === null) {
            return 'Keyring: none yet. Create it in the Security tab.';
        }
        try {
            $keyring = KeyringConfig::fromArray($this->dashboard->keyring);
        } catch (Throwable) {
            return 'Keyring: keyring.json cannot be read.';
        }

        return sprintf(
            'Keyring: %s, %s. Created %s.',
            $keyring->encryption->policy()->label(),
            Format::count(count($keyring->encryption->keys()), 'security key'),
            substr($keyring->createdAt, 0, 10),
        );
    }

    /**
     * @param  list<array<string, mixed>>  $containers
     */
    private function byProtection(array $containers): string
    {
        $parts = [];
        foreach ([Protection::Keyring, Protection::Own, Protection::None] as $protection) {
            $count = count(array_filter($containers, fn (array $container): bool => $container['protection'] === $protection->value));
            if ($count > 0) {
                $parts[] = "{$count} {$protection->label()}";
            }
        }

        return count($containers).($parts === [] ? '' : ' ('.implode(', ', $parts).')');
    }

    private function containers(int $pane, string $kind): Widget
    {
        $containers = $this->rows($pane);
        if ($containers === []) {
            return Theme::text("None yet. Create one with `securenotes {$kind}:create <name>`.", Theme::muted());
        }

        return $this->list($pane, array_map(fn (array $container): Line => Line::fromSpans(
            $this->openMark($container),
            Span::fromString(Format::column($container['name'], 22).' '),
            Span::styled(Format::column(Format::protection($container['protection']), 13), Theme::muted()),
            Span::fromString(Format::count($container['items'], 'item')),
        ), $containers));
    }

    private function recent(): Widget
    {
        $recent = $this->rows(self::RECENT);
        if ($recent === []) {
            return Theme::text('Nothing yet.', Theme::muted());
        }

        return $this->list(self::RECENT, array_map(fn (array $container): Line => Line::fromSpans(
            $this->openMark($container),
            Span::fromString(Format::column($container['name'], 24).' '),
            Span::styled(Format::column(ucfirst((string) $container['kind']), 8).Format::column(Format::protection($container['protection']), 13), Theme::muted()),
            Span::fromString(Format::column(Format::count($container['items'], 'item'), 11)),
            Span::styled('changed '.Format::ago($container['changed_at']), Theme::muted()),
        ), $recent));
    }

    /**
     * @param  array<string, mixed>  $container
     */
    private function openMark(array $container): Span
    {
        return Span::styled(($container['tui'] ? Format::OPEN : ' ').' ', Theme::notice());
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function rows(int $pane): array
    {
        return match ($pane) {
            self::PROJECTS => $this->dashboard->projects(),
            self::SPACES => $this->dashboard->spaces(),
            default => array_slice($this->dashboard->recent(), 0, self::RECENT_SHOWN),
        };
    }

    /**
     * @return array<string, mixed>|null
     */
    private function current(): ?array
    {
        $rows = $this->rows($this->pane);

        return $rows === [] ? null : $rows[min($this->selected[$this->pane], count($rows) - 1)];
    }

    private function paneTitle(int $pane, string $title): string
    {
        return $this->pane === $pane ? $title.' *' : $title;
    }

    /**
     * A list that shows its selection only while it is the active one. It scrolls to keep the selection in view.
     *
     * @param  non-empty-list<Line>  $lines
     */
    private function list(int $pane, array $lines): Widget
    {
        $active = $this->pane === $pane;

        return ListWidget::default()
            ->items(...array_map(fn (Line $line): ListItem => ListItem::new(Text::fromLine($line)), $lines))
            ->state(new ListState(0, $active ? min($this->selected[$pane], count($lines) - 1) : null))
            ->highlightSymbol($active ? '> ' : '')
            ->highlightStyle(Theme::highlight());
    }
}
