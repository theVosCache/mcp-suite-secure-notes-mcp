<?php

declare(strict_types=1);

namespace App\SecureNotes\Tui\Viewer;

use Closure;
use PhpTui\Term\Event\CharKeyEvent;
use PhpTui\Term\Event\CodedKeyEvent;
use PhpTui\Term\KeyCode;
use PhpTui\Term\KeyModifiers;
use PhpTui\Tui\Widget\Widget;
use TheVosCache\McpSuite\Tui\InputPane;
use TheVosCache\McpSuite\Tui\TextInput;

/**
 * A full-pane editor for a markdown body or a long text: Enter is a new line, Ctrl+S saves, Esc cancels.
 */
final readonly class BodyEditor
{
    public const string SAVE = 'save';

    public const string CANCEL = 'cancel';

    private TextInput $input;

    /**
     * @param  Closure(string): bool  $onSave  true when the editor may close
     */
    public function __construct(private string $title, string $text, public Closure $onSave)
    {
        $this->input = new TextInput($text, multiline: true);
    }

    public function value(): string
    {
        return $this->input->value();
    }

    public function handle(object $event): ?string
    {
        if ($event instanceof CharKeyEvent && ($event->modifiers & KeyModifiers::CONTROL) !== 0 && strtolower($event->char) === 's') {
            return self::SAVE;
        }
        if ($event instanceof CodedKeyEvent && $event->code === KeyCode::Esc) {
            return self::CANCEL;
        }
        $this->input->handle($event);

        return null;
    }

    public function build(): Widget
    {
        return InputPane::multiline($this->title, $this->input, true);
    }

    public function hint(): string
    {
        return 'Type the text · Enter new line · Ctrl+S save · Esc cancel';
    }
}
