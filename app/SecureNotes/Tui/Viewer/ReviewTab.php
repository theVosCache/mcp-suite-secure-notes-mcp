<?php

declare(strict_types=1);

namespace App\SecureNotes\Tui\Viewer;

use App\SecureNotes\Data\NoteReview;
use App\SecureNotes\Tui\ShownText;
use Closure;
use Illuminate\Support\Facades\Date;
use PhpTui\Term\KeyCode;
use PhpTui\Tui\Style\Modifier;
use PhpTui\Tui\Text\Line;
use PhpTui\Tui\Text\Span;
use TheVosCache\McpSuite\Common\Time\LocalTime;
use TheVosCache\McpSuite\Tui\MarkdownRenderer;
use TheVosCache\McpSuite\Tui\Theme;
use TheVosCache\McpSuite\Tui\TickResult;

/**
 * What AIs wrote through this project and its write-linked spaces, waiting for the user: a new note, a change, or a
 * requested deletion, each with what changed since the last reviewed version. a approves (a requested deletion:
 * deletes), r reverts (a new note goes, a changed one gets its reviewed version back, a deletion is called off), e edits
 * and so approves, d deletes.
 */
final class ReviewTab extends ViewerListTab
{
    /** How long something must be on screen before a key decides about it, unless the user picked it. */
    private const float LOOK_SECONDS = 1.0;

    /** The note on screen with its version. */
    private ?string $shown = null;

    private float $changedAt = 0.0;

    /** Whether the user just decided here, so that the next note comes up. */
    private bool $decided = false;

    /** Whether what is on screen came up after the user's own decision, and not by a change from elsewhere. */
    private bool $next = false;

    private bool $started = false;

    public function handle(object $event): void
    {
        parent::handle($event);
        $now = $this->onScreen();
        if ($now !== $this->shown) {
            // Another note, picked by the user's own key.
            $this->shown = $now;
            $this->changedAt = 0.0;
        }
    }

    public function tick(): TickResult
    {
        $result = parent::tick();
        $now = $this->onScreen();
        if ($this->started && $now !== $this->shown) {
            $this->changedAt = microtime(true);
            $this->next = $this->decided;
            $this->decided = false;
        }
        $this->started = true;
        $this->shown = $now;

        return $result;
    }

    public function title(): string
    {
        return 'Review'.($this->viewer->review === [] ? '' : ' ('.count($this->viewer->review).')');
    }

    protected function listTitle(): string
    {
        return 'Waiting for your review ('.count($this->viewer->review).')';
    }

    protected function detailTitle(): string
    {
        return 'What changed';
    }

    protected function listWidth(): int
    {
        return 40;
    }

    protected function empty(): string
    {
        return "Nothing waits for your review.\n\nWhat an AI writes through this project (its notes, and notes of linked spaces with a write link) shows up here until you approve or revert it.";
    }

    protected function items(): array
    {
        return array_map(fn (array $note): string => $this->where($note).' · '.$this->review($note)->label().' · '.$note['path'], $this->viewer->review);
    }

    protected function itemKeys(): array
    {
        return array_map(fn (array $note): string => "{$note['space']}|{$note['id']}", $this->viewer->review);
    }

    protected function detail(): string
    {
        return '';
    }

    protected function detailKey(): string
    {
        $note = $this->note();

        return $note === null ? '' : $note['id'].'|'.$note['version'];
    }

    protected function detailLines(): Closure
    {
        $note = $this->note();

        return fn (int $width): array => $note === null ? [] : $this->changeLines($note, $width);
    }

    protected function keys(): string
    {
        return $this->viewer->review === [] ? 'Nothing to review.' : 'Up/Down select. a approves, r reverts, e edits (and approves), d deletes. PgUp/PgDn scroll.';
    }

    protected function codedKey(KeyCode $code): void
    {
        if ($code === KeyCode::Delete) {
            $this->key('d');
        }
    }

    protected function key(string $char): void
    {
        $note = $this->note();
        if ($note === null) {
            return;
        }
        $ref = ['id' => $note['id'], ...($note['space'] === null ? [] : ['space' => $note['space']])];
        $shown = [...$ref, 'version' => $note['version']];
        // Approving asks nothing more, so also the next note must be seen first; the other keys ask or open it.
        $guarded = $this->next ? ['a'] : ['a', 'r', 'e', 'd'];
        if (in_array($char, $guarded, true) && microtime(true) - $this->changedAt < self::LOOK_SECONDS) {
            $this->viewer->message->set('This only just came on screen: look at it first, then press the key again.', true);

            return;
        }
        $title = $this->titleOf($note);
        $status = $this->review($note)->status;
        match ($char) {
            'a' => $this->decide('review.approve', $shown, $status === NoteReview::DELETE ? "Deleted '{$title}'." : "Approved '{$title}'."),
            'r' => $this->ask('Revert', match ($status) {
                NoteReview::NEW => "Revert the new note '{$title}'? It is deleted.",
                NoteReview::DELETE => "Keep '{$title}'? The deletion is called off.",
                default => "Put '{$title}' back as it was last reviewed? The AI's changes are lost.",
            }, 'Revert', function () use ($shown, $title): void {
                $this->decide('review.revert', $shown, "Reverted '{$title}'.");
            }),
            'e' => $this->editNote((string) $note['id'], $note['space']),
            'd' => $this->mayWrite($note['space']) ? $this->ask('Delete note', "Delete '{$title}'? This cannot be undone.", 'Delete', function () use ($ref, $note, $title): void {
                $this->decide('notes.delete', [...$ref, 'expected_updated_at' => $note['updated_at']], "Deleted '{$title}'.");
            }) : null,
            default => null,
        };
    }

    /**
     * @param  array<string, string>  $params
     */
    private function decide(string $method, array $params, string $done): void
    {
        $this->decided = $this->data->act($method, $params, $done) !== null;
        // Also when it was refused: then the note is not what this screen shows.
        $this->viewer->reload();
    }

    private function onScreen(): ?string
    {
        $note = $this->note();

        return $note === null ? null : "{$note['space']}|{$note['id']}|{$note['version']}";
    }

    protected function savedMessage(string $title): string
    {
        $this->decided = true;

        return "Saved and approved '{$title}'.";
    }

    /**
     * @param  array<string, mixed>  $note
     * @return list<Line>
     */
    private function changeLines(array $note, int $width): array
    {
        $markdown = new MarkdownRenderer;
        $review = $this->review($note);
        $lines = [
            ...$markdown->plain($note['path'].' ('.$this->where($note).')', $width, Theme::accent()->addModifier(Modifier::BOLD)),
            ...$markdown->plain(match ($review->status) {
                NoteReview::NEW => 'New note',
                NoteReview::CHANGED => 'Changed',
                default => 'Deletion requested',
            }.' by '.($review->by === '' ? 'an AI' : $review->by).', '.($review->at === '' ? 'date unknown' : LocalTime::format(Date::parse($review->at), 'Y-m-d H:i')).'.', $width, Theme::muted()),
            Line::fromString(''),
        ];
        if ($review->status === NoteReview::DELETE) {
            $lines = [...$lines, ...$markdown->plain('Approving deletes this note; reverting keeps it'.($review->previous === null ? '' : ' as last reviewed').'.', $width, Theme::danger()), Line::fromString('')];
        }
        foreach ($note['diff'] ?? [] as [$mark, $text]) {
            $style = match ($mark) {
                '+' => Theme::notice(),
                '-' => Theme::danger(),
                default => Theme::muted(),
            };
            foreach (ShownText::wrap($mark.' '.$text, $width) as $part) {
                $lines[] = Line::fromSpans(Span::styled($part, $style));
            }
        }

        return $lines;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function note(): ?array
    {
        return $this->viewer->review[$this->selected] ?? null;
    }

    /**
     * @param  array<string, mixed>  $note
     */
    private function review(array $note): NoteReview
    {
        return NoteReview::fromArray((array) $note['review']) ?? new NoteReview(NoteReview::CHANGED, '', '');
    }

    /**
     * @param  array<string, mixed>  $note
     */
    private function where(array $note): string
    {
        return $note['space'] === null ? 'Project' : 'Space '.($this->viewer->space($note['space'])['name'] ?? $note['space']);
    }

    /**
     * @param  array<string, mixed>  $note
     */
    private function titleOf(array $note): string
    {
        $path = explode('/', (string) $note['path']);

        return (string) end($path);
    }
}
