<?php

declare(strict_types=1);

namespace App\SecureNotes\Tui\Launch;

use App\SecureNotes\SecureNotes;
use Closure;
use RuntimeException;
use TheVosCache\McpSuite\Common\Home\HomeFolder;

/**
 * Opens a project or space in its own TUI process (`securenotes <kind> <slug>`) from the dashboard: in a new tmux
 * window, a new iTerm2 tab, or this terminal while the dashboard waits (ported from mdvrc's ViewerLauncher). The
 * dashboard never holds the container's keys; the TUI asks for them on its own lock screen. The service refuses a
 * second TUI for a container, so this only checks what the dashboard already knows.
 */
final readonly class Launcher
{
    public const string AUTO = 'auto';

    public const string TMUX = 'tmux';

    public const string ITERM = 'iterm';

    public const string HERE = 'here';

    /**
     * @param  (Closure(string): (string|false))|null  $env  reads an environment variable; getenv() by default
     */
    public function __construct(private LaunchRunner $runner, private string $home, private ?Closure $env = null) {}

    public static function make(): self
    {
        return new self(new ProcessLaunchRunner, resolve(HomeFolder::class)->path);
    }

    /**
     * Where a TUI opens: SECURENOTES_OPEN_IN (tmux, iterm, here), or with auto tmux inside tmux, else iTerm2 when
     * running in it, else this terminal.
     */
    public function where(): string
    {
        $setting = (string) $this->env('SECURENOTES_OPEN_IN');
        if (in_array($setting, [self::TMUX, self::ITERM, self::HERE], true)) {
            return $setting;
        }

        return match (true) {
            (string) $this->env('TMUX') !== '' => self::TMUX,
            $this->env('TERM_PROGRAM') === 'iTerm.app' => self::ITERM,
            default => self::HERE,
        };
    }

    /**
     * @param  array<string, mixed>  $container  as container.list gives it
     * @param  Closure(Closure, ?string): mixed  $suspend  runs work on the normal terminal
     *
     * @throws RuntimeException when it is already open or cannot be opened
     */
    public function open(array $container, Closure $suspend): string
    {
        if (($container['tui'] ?? false) === true) {
            throw new RuntimeException("'{$container['name']}' is already open in a viewer. Only one viewer per {$container['kind']}.");
        }
        $where = $this->where();
        if ($where === self::HERE) {
            $suspend(fn (): int => $this->runner->runInTerminal($this->command($container)), "Opening {$container['name']}. Quit it (Esc twice) to come back to the dashboard.");

            return "Back from {$container['name']}.";
        }
        $result = $this->runner->run($where === self::TMUX ? $this->tmux($container) : $this->iterm($container));
        if ($result['exit'] !== 0) {
            throw new RuntimeException($this->failure($where, $result['error']));
        }

        return $where === self::TMUX ? "Opened {$container['name']} in a new tmux window." : "Opened {$container['name']} in a new iTerm2 tab.";
    }

    /**
     * This securenotes (the PHAR or the checkout) with the same home.
     *
     * @param  array<string, mixed>  $container
     * @return list<string>
     */
    public function command(array $container): array
    {
        return ['env', 'SECURENOTES_HOME='.$this->home, ...SecureNotes::command(), (string) $container['kind'], (string) $container['slug']];
    }

    /**
     * The command as one shell line; on failure it waits for Enter, so the window does not vanish before the message
     * can be read.
     *
     * @param  array<string, mixed>  $container
     */
    public function shellLine(array $container): string
    {
        return implode(' ', array_map(escapeshellarg(...), $this->command($container))).' || { echo; read -r -p "Press Enter to close." _; }';
    }

    /**
     * @param  array<string, mixed>  $container
     * @return list<string>
     */
    private function tmux(array $container): array
    {
        return ['tmux', 'new-window', '-n', (string) $container['name'], $this->shellLine($container)];
    }

    /**
     * @param  array<string, mixed>  $container
     * @return list<string>
     */
    private function iterm(array $container): array
    {
        $line = str_replace(['\\', '"'], ['\\\\', '\\"'], 'exec sh -c '.escapeshellarg($this->shellLine($container)));

        return [
            'osascript',
            '-e', 'tell application "iTerm2"',
            '-e', 'tell current window',
            '-e', 'set viewerTab to (create tab with default profile)',
            '-e', 'tell current session of viewerTab to write text "'.$line.'"',
            '-e', 'end tell',
            '-e', 'end tell',
        ];
    }

    private function failure(string $where, string $error): string
    {
        $detail = $error === '' ? '' : ' ('.mb_strimwidth(preg_replace('/\s+/', ' ', $error) ?? '', 0, 120, '…').')';

        return match (true) {
            $where === self::ITERM && str_contains($error, '-1743') => 'iTerm2 may not be controlled yet. Allow it in System Settings, Privacy & Security, Automation.',
            $where === self::ITERM => 'Could not open an iTerm2 tab'.$detail.'.',
            default => 'Could not open a tmux window'.$detail.'.',
        };
    }

    private function env(string $name): string|false
    {
        return $this->env === null ? getenv($name) : ($this->env)($name);
    }
}
