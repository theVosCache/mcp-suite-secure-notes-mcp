<?php

declare(strict_types=1);

namespace App\SecureNotes\Tui;

use Closure;
use PhpTui\Term\Event\CharKeyEvent;
use PhpTui\Term\Event\CodedKeyEvent;
use PhpTui\Term\KeyCode;
use PhpTui\Tui\Extension\Core\Widget\GridWidget;
use PhpTui\Tui\Extension\Core\Widget\List\ListItem;
use PhpTui\Tui\Extension\Core\Widget\ListWidget;
use PhpTui\Tui\Layout\Constraint;
use PhpTui\Tui\Text\Line;
use PhpTui\Tui\Text\Text;
use PhpTui\Tui\Widget\Direction;
use PhpTui\Tui\Widget\Widget;
use TheVosCache\McpSuite\Tui\Form;
use TheVosCache\McpSuite\Tui\Tab;
use TheVosCache\McpSuite\Tui\Theme;
use TheVosCache\McpSuite\Tui\TickResult;

/**
 * A tab with a list on the left and the chosen item on the right, plus what most tabs need: a form (its error
 * shown under it, the form stays open), and a question before anything that removes something. Meant to be extended.
 */
abstract class ListTab implements Tab
{
    protected int $selected = 0;

    /** The selected item by itemKeys(): it stays selected when the rows move. */
    private ?string $selectedKey = null;

    private int $seen = -1;

    private ?Form $form = null;

    /** @var (Closure(Form): bool)|null true when the form may close */
    private ?Closure $onSubmit = null;

    private string $formError = '';

    /** @var array{title: string, text: string, label: string, action: Closure(): void}|null */
    private ?array $question = null;

    private int $answer = 0;

    public function __construct(protected readonly ScreenData $data) {}

    /**
     * @return list<string|Line> one line per item
     */
    abstract protected function items(): array;

    abstract protected function detail(): string;

    /**
     * What tells the items apart, one per item; empty selects by row number.
     *
     * @return list<string>
     */
    protected function itemKeys(): array
    {
        return [];
    }

    /**
     * Keeps the selection on its item, wherever that is now. When it is gone, the one that took its place is selected.
     */
    protected function follow(): void
    {
        $keys = $this->itemKeys();
        $row = $this->selectedKey === null ? false : array_search($this->selectedKey, $keys, true);
        if ($row !== false) {
            $this->selected = $row;
        } elseif ($keys !== []) {
            $this->selected = max(0, min($this->selected, count($keys) - 1));
        }
        $this->selectedKey = $keys[$this->selected] ?? null;
    }

    private function select(int $row): void
    {
        $this->selected = $row;
        $this->selectedKey = null;
        $this->follow();
    }

    abstract protected function listTitle(): string;

    abstract protected function detailTitle(): string;

    /** The keys of this tab, for the status line. */
    abstract protected function keys(): string;

    protected function empty(): string
    {
        return 'Nothing here yet.';
    }

    /** A key press counts as activity (a container TUI tells the service, for its idle lock). */
    protected function activity(): void
    {
        $this->data->activity();
    }

    /**
     * What the detail pane shows (a tab may draw its own).
     */
    protected function detailWidget(): Widget
    {
        return Theme::text($this->detail());
    }

    /** What the detail pane says while the list is empty. */
    protected function emptyDetail(): string
    {
        return '';
    }

    /**
     * The chosen item with its pane.
     */
    protected function detailPane(bool $empty): Widget
    {
        return Theme::pane($this->detailTitle(), $empty ? Theme::text($this->emptyDetail(), Theme::muted()) : $this->detailWidget());
    }

    /**
     * Where the list and the chosen item go: beside each other.
     */
    protected function arrange(Widget $list, Widget $detail): Widget
    {
        return GridWidget::default()
            ->direction(Direction::Horizontal)
            ->constraints(Constraint::percentage(45), Constraint::percentage(55))
            ->widgets($list, $detail);
    }

    /** A key that is not for the list itself. */
    protected function key(string $char): void {}

    /** A coded key (arrows other than up and down) that is not for the list itself. */
    protected function codedKey(KeyCode $code): void {}

    /**
     * @param  Closure(Form): bool  $onSubmit  returns true when the form may close
     */
    protected function openForm(Form $form, Closure $onSubmit): void
    {
        $this->form = $form;
        $this->onSubmit = $onSubmit;
        $this->formError = '';
    }

    /**
     * @param  Closure(): void  $action
     */
    protected function ask(string $title, string $text, string $label, Closure $action): void
    {
        $this->question = ['title' => $title, 'text' => $text, 'label' => $label, 'action' => $action];
        $this->answer = 0;
    }

    /**
     * Shows a recovery key before the change that needs it is made, and goes on only when the user typed its end: a lost
     * answer, a stray Enter or a lock can then not take it away unseen. Esc stops, and nothing is changed.
     *
     * @param  Closure(): bool  $then  makes the change; true when it was made
     */
    protected function showRecoveryKey(string $key, Closure $then): void
    {
        $this->openForm(
            (new Form('Recovery key: write it down now, it is shown only here', "{$key}\n\nType its last 8 characters above to go on. Nothing is changed before that; Esc stops here."))
                ->text('end', 'The last 8 characters of the recovery key'),
            function (Form $form) use ($key, $then): bool {
                if (strcasecmp(trim($form->value('end')), substr($key, -8)) !== 0) {
                    $this->formError = 'These are not the last 8 characters of the recovery key above.';

                    return false;
                }
                $this->formError = '';

                return $then();
            },
        );
    }

    /**
     * Runs a change through the API; false (and the error under the form) when the service refused it.
     *
     * @param  array<string, mixed>  $params
     */
    protected function change(string $method, array $params, string $done): bool
    {
        $answer = $this->data->act($method, $params, $done);
        if ($answer === null) {
            $this->formError = (string) $this->data->message->text();

            return false;
        }

        return true;
    }

    public function handle(object $event): void
    {
        $this->activity();
        $this->follow();
        if ($this->form instanceof Form) {
            $result = $this->form->handle($event);
            if ($result === Form::CANCEL) {
                $this->form = null;
            } elseif ($result === Form::SUBMIT && $this->onSubmit instanceof Closure) {
                $form = $this->form;
                // The action may have opened another form.
                if (($this->onSubmit)($form) && $this->form === $form) {
                    $this->form = null;
                }
            }

            return;
        }
        if ($this->question !== null) {
            if ($event instanceof CodedKeyEvent && in_array($event->code, [KeyCode::Left, KeyCode::Right], true)) {
                $this->answer = 1 - $this->answer;
            } elseif ($event instanceof CodedKeyEvent && $event->code === KeyCode::Enter) {
                $action = $this->question['action'];
                $chosen = $this->answer === 1;
                $this->question = null;
                if ($chosen) {
                    $action();
                }
            } elseif ($event instanceof CodedKeyEvent && $event->code === KeyCode::Esc) {
                $this->question = null;
            }

            return;
        }
        if ($event instanceof CodedKeyEvent) {
            match ($event->code) {
                KeyCode::Up => $this->select(max(0, $this->selected - 1)),
                KeyCode::Down => $this->select(min(max(0, count($this->items()) - 1), $this->selected + 1)),
                KeyCode::Home => $this->select(0),
                KeyCode::End => $this->select(max(0, count($this->items()) - 1)),
                default => $this->codedKey($event->code),
            };

            return;
        }
        if ($event instanceof CharKeyEvent) {
            $this->key($event->char);
        }
    }

    public function build(): Widget
    {
        if ($this->form instanceof Form) {
            return GridWidget::default()
                ->direction(Direction::Vertical)
                ->constraints(Constraint::min(6), Constraint::length(3))
                ->widgets($this->form->build(), Theme::pane('Service', Theme::text($this->formError, Theme::danger())));
        }

        $this->follow();
        $items = $this->items();
        $this->selected = min($this->selected, max(0, count($items) - 1));
        $main = $this->arrange(
            Theme::pane($this->listTitle(), $items === [] ? Theme::text($this->empty(), Theme::muted()) : ListWidget::default()
                ->items(...array_map(fn (string|Line $item): ListItem => ListItem::new(Text::fromLine(is_string($item) ? Line::fromString($item) : $item)), $items))
                ->select($this->selected)
                ->highlightSymbol('> ')
                ->highlightStyle(Theme::highlight())),
            $this->detailPane($items === []),
        );

        return $this->question === null
            ? $main
            : Theme::overlay($main, $this->question['title'], $this->question['text']."\n\n".Theme::confirmButtons($this->answer, $this->question['label']));
    }

    public function isEditing(): bool
    {
        return $this->form instanceof Form || $this->question !== null;
    }

    public function hint(): string
    {
        return match (true) {
            $this->form instanceof Form => $this->form->hint(),
            $this->question !== null => 'Left/Right choose, Enter confirms, Esc cancels.',
            default => $this->keys(),
        };
    }

    public function tick(): TickResult
    {
        $this->data->tick();
        if ($this->seen !== $this->data->version) {
            $this->seen = $this->data->version;
            $this->follow();

            return TickResult::Redraw;
        }

        return TickResult::Idle;
    }
}
