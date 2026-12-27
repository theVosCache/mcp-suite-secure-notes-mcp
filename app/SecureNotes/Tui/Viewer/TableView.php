<?php

declare(strict_types=1);

namespace App\SecureNotes\Tui\Viewer;

use App\SecureNotes\Data\Table;
use PhpTui\Tui\Display\Area;
use PhpTui\Tui\Extension\Core\Widget\Buffer\BufferContext;
use PhpTui\Tui\Extension\Core\Widget\BufferWidget;
use PhpTui\Tui\Extension\Core\Widget\Table\TableCell;
use PhpTui\Tui\Extension\Core\Widget\Table\TableRow;
use PhpTui\Tui\Extension\Core\Widget\Table\TableState;
use PhpTui\Tui\Extension\Core\Widget\TableWidget;
use PhpTui\Tui\Layout\Constraint;
use PhpTui\Tui\Position\Position;
use PhpTui\Tui\Style\Modifier;
use PhpTui\Tui\Style\Style;
use PhpTui\Tui\Text\Line;
use PhpTui\Tui\Text\Text;
use PhpTui\Tui\Widget\Widget;
use TheVosCache\McpSuite\Tui\Theme;

/**
 * Draws a table note: a bold header, columns as wide as their content (up to a limit), and, in the editor, the
 * cursor cell highlighted. Long cells wrap within their column, so a row grows as tall as its longest cell (up to
 * the height of the area); with $wrap off every row is one line and long cells end in an ellipsis. It draws itself,
 * because only then it knows the size: it shows as many columns as fit, starting far enough to the right that the
 * cursor column is visible. Without a cursor (the preview) it shows from its own scroll position, which scroll()
 * moves and drawing keeps within the table.
 */
final class TableView
{
    private const int MAX_COLUMN_WIDTH = 40;

    private const int MIN_COLUMN_WIDTH = 3;

    private const int SPACING = 2;

    public bool $wrap = true;

    private int $firstColumn = 0;

    private int $firstRow = 0;

    /**
     * Rows that fit below the header at the last draw, for paging.
     */
    private int $pageRows = 1;

    /**
     * Kept between draws, so the editor's rows only scroll when the cursor leaves them.
     */
    private TableState $state;

    public function __construct()
    {
        $this->state = new TableState;
    }

    public function scroll(int $columns = 0, int $rows = 0): void
    {
        $this->firstColumn = max(0, $this->firstColumn + $columns);
        $this->firstRow = max(0, $this->firstRow + $rows);
    }

    public function page(int $direction): void
    {
        $this->scroll(rows: $direction * max(1, $this->pageRows - 1));
    }

    public function top(): void
    {
        $this->firstRow = 0;
    }

    public function bottom(): void
    {
        $this->firstRow = PHP_INT_MAX;
    }

    public function reset(): void
    {
        $this->firstColumn = 0;
        $this->firstRow = 0;
        $this->state = new TableState;
    }

    /**
     * @param  array{0: int, 1: int}|null  $cursor  row and column of the cursor cell; null shows no cursor
     */
    public function widget(Table $table, ?array $cursor = null): Widget
    {
        return BufferWidget::new(function (BufferContext $context) use ($table, $cursor): void {
            $area = $context->area;
            $widths = $this->widths($table);
            // The cursor's row marker takes two columns in the editor.
            $across = $area->width - ($cursor === null ? 0 : 2);
            if ($this->wrap && array_sum(array_map(fn (int $w): int => $w + self::SPACING, $widths)) <= $across) {
                $widths = $this->spread($table, $widths, $across);
            }

            if ($cursor === null) {
                $this->firstColumn = $first = min($this->firstColumn, $this->lastFirstColumn($widths, $area->width));
            } else {
                $first = $this->firstColumn($widths, $cursor[1], $area->width);
            }

            $visible = [];
            $used = 0;
            for ($column = $first; $column < count($widths) && $used < $area->width; $column++) {
                $visible[] = $column;
                $used += $widths[$column] + self::SPACING;
            }

            // Every cell as lines; a row is as tall as its tallest cell, but never taller than the area below the
            // header (and the rows line), or it would not show at all.
            $tallest = max(1, $area->height - 2);
            $cells = [];
            $heights = [];
            foreach ($table->rows as $index => $row) {
                foreach ($visible as $column) {
                    $cells[$index][$column] = $this->lines($row['cells'][$column], $widths[$column], $tallest);
                }

                $heights[] = max(1, ...array_map(count(...), $cells[$index] ?? [[]]));
            }

            // In the preview, the last line says which rows show when not all of them fit.
            $position = $cursor === null && array_sum($heights) > $area->height - 1 && $area->height > 3;
            if ($position) {
                $area = Area::fromScalars($area->position->x, $area->position->y, $area->width, max(0, $area->height - 1));
            }

            $room = max(1, $area->height - 1);
            if ($cursor === null) {
                $this->firstRow = min($this->firstRow, $this->lastFirstRow($heights, $room));
                $this->state->offset = $this->firstRow;
                $this->state->selected = null;
            } else {
                // Never further down than needed, also after the rows got shorter (wrapping off, rows deleted).
                $this->state->offset = min($this->state->offset, $this->lastFirstRow($heights, $room));
                $this->state->selected = $table->rows === [] ? null : $cursor[0];
            }

            $more = ($first > 0 ? '◀ ' : '').(end($visible) < count($widths) - 1 ? ' ▶' : '');
            $header = TableRow::fromCells(...array_map(
                fn (int $column): TableCell => new TableCell(Text::fromLine(Line::fromString($this->fit($table->columns[$column], $widths[$column]))), Style::default()->addModifier(Modifier::BOLD)->addModifier(Modifier::UNDERLINED)),
                $visible,
            ));

            $rows = [];
            foreach ($table->rows as $index => $row) {
                $rows[] = TableRow::fromCells(...array_map(
                    fn (int $column): TableCell => new TableCell(
                        Text::fromLines(...array_map(Line::fromString(...), $cells[$index][$column])),
                        $cursor !== null && $cursor[0] === $index && $cursor[1] === $column ? Theme::highlight() : Style::default(),
                    ),
                    $visible,
                ))->height($heights[$index]);
            }

            $context->draw(
                TableWidget::default()
                    ->header($header)
                    ->rows(...$rows)
                    // php-tui's table puts no space between columns by default, so each column brings its own.
                    ->widths(...array_map(fn (int $column): Constraint => Constraint::length($widths[$column] + self::SPACING), $visible))
                    ->highlightSymbol('▸ ')
                    ->state($this->state),
                $area,
            );

            $this->pageRows = $this->rowsFrom($heights, $this->state->offset, $room);

            if ($rows === [] && $area->height > 1) {
                $context->buffer->putString(Position::at($area->left(), $area->top() + 1), '(no rows yet)', Theme::muted(), $area->width);
            }

            if ($position) {
                $text = 'rows '.($this->firstRow + 1).'-'.($this->firstRow + $this->pageRows).' of '.count($table->rows);
                $context->buffer->putString(Position::at(max($context->area->left(), $context->area->right() - mb_strlen($text)), max(0, $context->area->bottom() - 1)), $text, Theme::muted(), mb_strlen($text));
            }

            if ($more !== '' && $context->area->width > 4) {
                $context->buffer->putString(
                    Position::at(max(0, $context->area->right() - mb_strlen($more)), $context->area->top()),
                    $more,
                    Theme::muted(),
                    mb_strlen($more),
                );
            }
        });
    }

    /**
     * A cell as the lines it takes: wrapped at its column width (or cut to one line with $wrap off), at most
     * $tallest lines, the last one ending in an ellipsis when there was more.
     *
     * @return list<string>
     */
    private function lines(string $text, int $width, int $tallest): array
    {
        if (! $this->wrap || mb_strwidth($text) <= $width) {
            return [$this->fit($text, $width)];
        }

        $lines = [];
        $line = '';
        foreach (preg_split('/\s+/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
            // A word longer than the column is broken over lines.
            while (mb_strwidth($word) > $width) {
                if ($line !== '') {
                    $lines[] = $line;
                    $line = '';
                }

                $part = mb_strimwidth($word, 0, $width);
                $lines[] = $part;
                $word = mb_substr($word, mb_strlen($part));
            }

            if ($word === '') {
                continue;
            }

            if ($line === '' || mb_strwidth($line.' '.$word) <= $width) {
                $line = $line === '' ? $word : $line.' '.$word;
            } else {
                $lines[] = $line;
                $line = $word;
            }
        }

        if ($line !== '' || $lines === []) {
            $lines[] = $line;
        }

        if (count($lines) > $tallest) {
            $lines = array_slice($lines, 0, $tallest);
            $last = (string) array_pop($lines);
            $lines[] = mb_strimwidth($last.' …', 0, $width, '…');
        }

        return $lines;
    }

    /**
     * How many rows, from $first on, fit in $room lines (at least one).
     *
     * @param  list<int>  $heights
     */
    private function rowsFrom(array $heights, int $first, int $room): int
    {
        $count = 0;
        $used = 0;
        for ($row = $first; $row < count($heights) && $used + $heights[$row] <= $room; $row++) {
            $used += $heights[$row];
            $count++;
        }

        return max(1, min($count, count($heights) - $first));
    }

    /**
     * The lowest row the preview may start at: scrolling further would only leave the bottom part empty.
     *
     * @param  list<int>  $heights
     */
    private function lastFirstRow(array $heights, int $room): int
    {
        $first = count($heights);
        $used = 0;
        while ($first > 0 && $used + $heights[$first - 1] <= $room) {
            $used += $heights[--$first];
        }

        return min($first, max(0, count($heights) - 1));
    }

    /**
     * @return list<int>
     */
    private function widths(Table $table): array
    {
        return array_map(fn (int $width): int => min(self::MAX_COLUMN_WIDTH, $width), $this->contentWidths($table));
    }

    /**
     * How wide each column's widest cell (or its name) is.
     *
     * @return list<int>
     */
    private function contentWidths(Table $table): array
    {
        $widths = [];
        foreach ($table->columns as $index => $column) {
            $width = mb_strwidth($column);
            foreach ($table->rows as $row) {
                $width = max($width, mb_strwidth($row['cells'][$index]));
            }

            $widths[] = max(self::MIN_COLUMN_WIDTH, $width);
        }

        return $widths;
    }

    /**
     * When every column fits, the room left over goes to the columns that hold longer text, so they wrap less.
     *
     * @param  list<int>  $widths
     * @return list<int>
     */
    private function spread(Table $table, array $widths, int $room): array
    {
        $spare = $room - array_sum(array_map(fn (int $w): int => $w + self::SPACING, $widths));
        $spread = [];
        foreach ($this->contentWidths($table) as $column => $content) {
            $extra = max(0, min($spare, $content - $widths[$column]));
            $spread[] = $widths[$column] + $extra;
            $spare -= $extra;
        }

        return $spread;
    }

    /**
     * The leftmost column to show, so that $cursor fits on the right.
     *
     * @param  list<int>  $widths
     */
    private function firstColumn(array $widths, int $cursor, int $width): int
    {
        $first = 0;
        while ($first < $cursor && array_sum(array_map(fn (int $w): int => $w + self::SPACING, array_slice($widths, $first, $cursor - $first + 1))) > $width) {
            $first++;
        }

        return $first;
    }

    /**
     * The rightmost column the preview may start at: scrolling further would only leave the right part empty.
     *
     * @param  list<int>  $widths
     */
    private function lastFirstColumn(array $widths, int $width): int
    {
        $first = count($widths) - 1;
        while ($first > 0 && array_sum(array_map(fn (int $w): int => $w + self::SPACING, array_slice($widths, $first - 1))) <= $width) {
            $first--;
        }

        return max(0, $first);
    }

    private function fit(string $text, int $width): string
    {
        return mb_strwidth($text) <= $width ? $text : mb_strimwidth($text, 0, $width, '…');
    }
}
