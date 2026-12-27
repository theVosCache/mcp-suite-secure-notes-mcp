<?php

declare(strict_types=1);

namespace App\SecureNotes\Tui;

use PhpTui\Tui\Extension\Core\Widget\Buffer\BufferContext;
use PhpTui\Tui\Extension\Core\Widget\BufferWidget;
use PhpTui\Tui\Position\Position;
use PhpTui\Tui\Widget\Widget;
use TheVosCache\McpSuite\Tui\StatusMessage;
use TheVosCache\McpSuite\Tui\Tab;
use TheVosCache\McpSuite\Tui\TakesEscape;
use TheVosCache\McpSuite\Tui\TickResult;

/**
 * Around every tab of a screen: whatever the tab draws, and what it says on the status line, reaches the terminal
 * without control characters (ShownText). Here once, so no tab can forget it.
 */
final readonly class SafeTab implements Tab, TakesEscape
{
    public function __construct(public Tab $tab, private StatusMessage $message) {}

    /**
     * @param  list<Tab>  $tabs
     * @return list<Tab>
     */
    public static function around(array $tabs, StatusMessage $message): array
    {
        return array_map(fn (Tab $tab): Tab => new self($tab, $message), $tabs);
    }

    public function title(): string
    {
        return ShownText::clean($this->tab->title());
    }

    public function build(): Widget
    {
        $drawn = $this->tab->build();

        return BufferWidget::new(function (BufferContext $context) use ($drawn): void {
            $context->draw($drawn);
            for ($y = $context->area->top(); $y < $context->area->bottom(); $y++) {
                for ($x = $context->area->left(); $x < $context->area->right(); $x++) {
                    $cell = $context->buffer->get(Position::at($x, $y));
                    $cell->setChar(ShownText::character($cell->char));
                }
            }
        });
    }

    public function handle(object $event): void
    {
        $this->tab->handle($event);
        $this->cleanMessage();
    }

    public function isEditing(): bool
    {
        return $this->tab->isEditing();
    }

    public function takesEscape(): bool
    {
        return $this->tab instanceof TakesEscape && $this->tab->takesEscape();
    }

    public function hint(): string
    {
        return ShownText::clean($this->tab->hint());
    }

    public function tick(): TickResult
    {
        $result = $this->tab->tick();
        $this->cleanMessage();

        return $result;
    }

    private function cleanMessage(): void
    {
        $text = $this->message->text();
        if ($text !== null && $text !== ShownText::clean($text)) {
            $this->message->set(ShownText::clean($text), $this->message->isError());
        }
    }
}
