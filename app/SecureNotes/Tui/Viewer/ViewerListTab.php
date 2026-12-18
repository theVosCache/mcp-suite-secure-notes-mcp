<?php

declare(strict_types=1);

namespace App\SecureNotes\Tui\Viewer;

use App\SecureNotes\Tui\ListTab;
use Closure;
use PhpTui\Tui\Widget\Widget;

/**
 * A list tab of a container TUI, with a full-pane text editor on top of what ListTab gives.
 */
abstract class ViewerListTab extends ListTab
{
    private ?BodyEditor $editor = null;

    public function __construct(protected readonly ViewerData $viewer)
    {
        parent::__construct($viewer);
    }

    /**
     * @param  Closure(string): bool  $onSave  true when the editor may close
     */
    protected function edit(string $title, string $text, Closure $onSave): void
    {
        $this->editor = new BodyEditor($title, $text, $onSave);
    }

    public function handle(object $event): void
    {
        if ($this->editor instanceof BodyEditor) {
            $this->activity();
            $result = $this->editor->handle($event);
            if ($result === BodyEditor::CANCEL || ($result === BodyEditor::SAVE && ($this->editor->onSave)($this->editor->value()))) {
                $this->editor = null;
            }

            return;
        }
        parent::handle($event);
    }

    public function build(): Widget
    {
        return $this->editor instanceof BodyEditor ? $this->editor->build() : parent::build();
    }

    public function isEditing(): bool
    {
        return $this->editor instanceof BodyEditor || parent::isEditing();
    }

    public function hint(): string
    {
        return $this->editor instanceof BodyEditor ? $this->editor->hint() : parent::hint();
    }
}
