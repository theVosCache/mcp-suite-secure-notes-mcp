<?php

declare(strict_types=1);

namespace App\SecureNotes\Tui\Viewer;

/**
 * What AIs wrote through this project and its write-linked spaces, waiting for the user: a new note, a change (with
 * a line diff against the last reviewed version), or a requested deletion. a approves, r reverts (asks).
 */
final class ReviewTab extends ViewerListTab
{
    public function title(): string
    {
        return 'Review'.($this->viewer->review === [] ? '' : ' ('.count($this->viewer->review).')');
    }

    protected function listTitle(): string
    {
        return 'Waiting for review';
    }

    protected function detailTitle(): string
    {
        return 'What changed';
    }

    protected function empty(): string
    {
        return 'Nothing waits for review.';
    }

    protected function items(): array
    {
        return array_map(function (array $note): string {
            $review = $note['review'] ?? [];

            return ($note['space'] === null ? '' : "[{$note['space']}] ").$note['path'].'  '.($review['status'] ?? '').' by '.($review['by'] ?? '?');
        }, $this->viewer->review);
    }

    protected function detail(): string
    {
        $note = $this->viewer->review[$this->selected] ?? null;
        if ($note === null) {
            return '';
        }

        return implode("\n", array_map(function (mixed $line): string {
            if (is_array($line)) {
                $sign = match ($line['type'] ?? $line[0] ?? '') {
                    'add', '+' => '+ ',
                    'remove', '-' => '- ',
                    default => '  ',
                };

                return $sign.((string) ($line['text'] ?? $line[1] ?? ''));
            }

            return (string) $line;
        }, $note['diff'] ?? []));
    }

    protected function keys(): string
    {
        return '↑↓ choose · a approve · r revert (asks) · Tab next tab · Esc lock';
    }

    protected function key(string $char): void
    {
        $note = $this->viewer->review[$this->selected] ?? null;
        if ($note === null) {
            return;
        }
        $ref = array_filter(['id' => $note['id'], 'space' => $note['space']], fn (mixed $value): bool => $value !== null);
        match ($char) {
            'a' => $this->data->act('review.approve', $ref, "Approved {$note['path']}."),
            'r' => $this->ask('Revert', "Undo what the AI did to {$note['path']}?", 'Revert', function () use ($ref, $note): void {
                $this->data->act('review.revert', $ref, "Reverted {$note['path']}.");
            }),
            default => null,
        };
    }
}
