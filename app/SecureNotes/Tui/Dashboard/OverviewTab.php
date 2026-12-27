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
use PhpTui\Tui\Extension\Core\Widget\Buffer\BufferContext;
use PhpTui\Tui\Extension\Core\Widget\BufferWidget;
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

    /** The summary's five lines and its border. */
    private const int SUMMARY_HEIGHT = 7;

    /** What a row has besides its columns: the border, the padding, the selection's mark and the ● of an open one. */
    private const int ROW_EDGES = 8;

    private int $pane = self::PROJECTS;

    /** @var array<int, int> the selected row per list */
    private array $selected = [self::PROJECTS => 0, self::SPACES => 0, self::RECENT => 0];

    /** @var array<int, string|null> the selected project or space per list ("kind:slug"): the rows can move */
    private array $chosen = [self::PROJECTS => null, self::SPACES => null, self::RECENT => null];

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
        // Drawn when the size is known: the summary keeps its lines and the lists share the rest, and a row fits.
        return BufferWidget::new(function (BufferContext $context): void {
            [$width, $lists] = [$context->area->width, max(0, $context->area->height - self::SUMMARY_HEIGHT)];
            $context->draw(GridWidget::default()
                ->direction(Direction::Vertical)
                ->constraints(Constraint::length(self::SUMMARY_HEIGHT), Constraint::length(intdiv($lists + 1, 2)), Constraint::min(0))
                ->widgets(
                    Theme::pane('securenotes', Theme::text($this->summary())),
                    GridWidget::default()
                        ->direction(Direction::Horizontal)
                        ->constraints(Constraint::percentage(50), Constraint::percentage(50))
                        ->widgets(
                            Theme::pane($this->paneTitle(self::PROJECTS, 'Projects ('.Format::OPEN.' open in a viewer)'), $this->containers(self::PROJECTS, 'project', intdiv($width, 2))),
                            Theme::pane($this->paneTitle(self::SPACES, 'Spaces'), $this->containers(self::SPACES, 'space', intdiv($width, 2))),
                        ),
                    Theme::pane($this->paneTitle(self::RECENT, 'Recent activity'), $this->recent($width)),
                ));
        });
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
            KeyCode::Up => $this->select(max(0, $this->position($this->pane) - 1)),
            KeyCode::Down => $this->select(min($last, $this->position($this->pane) + 1)),
            KeyCode::Home => $this->select(0),
            KeyCode::End => $this->select($last),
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
        if ($this->dashboard->keyringDamaged) {
            return 'Keyring: keyring.json cannot be read.';
        }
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

    private function containers(int $pane, string $kind, int $width): Widget
    {
        $containers = $this->rows($pane);
        if ($containers === []) {
            return Theme::text("None yet. Create one with `securenotes {$kind}:create <name>`.", Theme::muted());
        }

        // On a narrow screen the protection goes: the summary counts it, and Recent activity and the tabs show it.
        $protection = $width >= 47 ? 13 : 0;
        $name = max(8, min(22, $width - self::ROW_EDGES - 1 - $protection - 9));

        return $this->list($pane, array_map(fn (array $container): Line => Line::fromSpans(
            $this->openMark($container),
            Span::fromString(Format::column($container['name'], $name).' '),
            Span::styled($protection === 0 ? '' : Format::column(Format::protection($container['protection']), $protection), Theme::muted()),
            Span::fromString(Format::count($container['items'], 'item')),
        ), $containers));
    }

    private function recent(int $width): Widget
    {
        $recent = $this->rows(self::RECENT);
        if ($recent === []) {
            return Theme::text('Nothing yet.', Theme::muted());
        }

        // The columns after the name, and "changed 11 months ago".
        $name = max(8, min(24, $width - self::ROW_EDGES - 1 - 8 - 13 - 11 - 21));

        return $this->list(self::RECENT, array_map(fn (array $container): Line => Line::fromSpans(
            $this->openMark($container),
            Span::fromString(Format::column($container['name'], $name).' '),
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

        return $rows === [] ? null : $rows[$this->position($this->pane)];
    }

    private function select(int $row): void
    {
        $this->selected[$this->pane] = $row;
        $this->chosen[$this->pane] = null;
        $this->position($this->pane);
    }

    /**
     * The row of the selected project or space, wherever it is now; when it is gone, the row that took its place.
     */
    private function position(int $pane): int
    {
        $keys = array_map(fn (array $container): string => "{$container['kind']}:{$container['slug']}", $this->rows($pane));
        $row = $this->chosen[$pane] === null ? false : array_search($this->chosen[$pane], $keys, true);
        $this->selected[$pane] = $row === false ? max(0, min($this->selected[$pane], count($keys) - 1)) : $row;
        $this->chosen[$pane] = $keys[$this->selected[$pane]] ?? null;

        return $this->selected[$pane];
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
            ->state(new ListState(0, $active ? $this->position($pane) : null))
            ->highlightSymbol($active ? '> ' : '')
            ->highlightStyle(Theme::highlight());
    }
}
