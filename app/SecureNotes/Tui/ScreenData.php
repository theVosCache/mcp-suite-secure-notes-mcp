<?php

declare(strict_types=1);

namespace App\SecureNotes\Tui;

use TheVosCache\McpSuite\Tui\StatusMessage;
use Throwable;

/**
 * What a screen shows, loaded through its backend: loaded again on events (and when asked), with the status line for
 * errors. A tab compares `version` to know when to redraw.
 */
abstract class ScreenData
{
    /** Raised every time something was loaded again. */
    public int $version = 0;

    /** Why the last load failed; null after one that went well. */
    public ?string $problem = null;

    protected bool $dirty = true;

    /** Until when tick() leaves the service alone, so the screen is drawn and keys are handled first. */
    private float $restUntil = 0.0;

    /** onEvents() took something off the screen: that has to be drawn before anything is loaded. */
    protected bool $drawFirst = false;

    public function __construct(public readonly Backend $backend, public readonly StatusMessage $message = new StatusMessage) {}

    /**
     * Load what the screen shows.
     */
    abstract protected function load(): void;

    /**
     * React to the events that arrived (default: load again).
     *
     * @param  list<array<string, mixed>>  $events
     */
    protected function onEvents(array $events): void
    {
        $this->dirty = true;
    }

    public function tick(): bool
    {
        return microtime(true) >= $this->restUntil && $this->update(false);
    }

    /**
     * Loads now, for a step that goes on with what the service answers (opening, unlocking, locking, whether a change
     * was made). Everything else asks with reload(), and the screen's own tick loads.
     */
    public function loadNow(): void
    {
        $this->dirty = true;
        $this->update(true);
    }

    /**
     * @param  bool  $now  also when something was hidden that is still on the screen
     */
    private function update(bool $now): bool
    {
        $events = $this->backend->events();
        if ($events !== []) {
            $this->onEvents($events);
        }
        $drawFirst = $this->drawFirst;
        $this->drawFirst = false;
        if ($drawFirst && ! $now) {
            // Reaching the service can take long, or fail for good (the tool was removed).
            $this->restUntil = microtime(true) + 0.3;
            $this->version++;

            return true;
        }
        if (! $this->dirty) {
            return false;
        }
        $this->dirty = false;
        try {
            $this->load();
            $this->problem = null;
            $this->restUntil = 0.0;
        } catch (Throwable $exception) {
            $this->dirty = true;
            $this->problem = $exception->getMessage();
            $this->message->set('The service does not answer: '.$exception->getMessage(), true);
            // Each try can take long: in between, the screen is drawn and keys work.
            $this->restUntil = microtime(true) + 2.0;
        }
        $this->version++;

        return true;
    }

    /**
     * A key press in the screen (default: nothing; a container TUI tells the service).
     */
    public function activity(): void {}

    public function reload(): void
    {
        $this->dirty = true;
    }

    /**
     * A change through the API; its error goes to the status line.
     *
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>|null null after an error
     */
    public function act(string $method, array $params = [], ?string $done = null): ?array
    {
        try {
            $answer = $this->backend->call($method, $params);
        } catch (Throwable $exception) {
            $this->message->set($exception->getMessage(), true);

            return null;
        }
        if ($done !== null) {
            $this->message->set($done);
        }
        $this->reload();

        return $answer;
    }
}
