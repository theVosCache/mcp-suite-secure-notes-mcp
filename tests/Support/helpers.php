<?php

declare(strict_types=1);

use App\SecureNotes\Tui\Viewer\ReviewTab;
use PhpTui\Term\KeyCode;
use TheVosCache\McpSuite\Tui\TabbedViewer;
use TheVosCache\McpSuite\Tui\Testing\Keys;
use TheVosCache\McpSuite\Tui\Testing\Render;

/**
 * The test's own temporary home (TestCase made it, with a cheap Argon2id). Kept under mdvrc's name, so its ported
 * tests read the same.
 */
function useTemporaryHome(): string
{
    return test()->home;
}

/**
 * Types this on a screen's lock screen (nothing: a security key), presses Enter and lets every stage run.
 */
function openScreen(TabbedViewer $viewer, string $typed = 'keyring password'): void
{
    Keys::type($viewer, $typed);
    Keys::press($viewer, KeyCode::Enter);
    runStages($viewer);
}

/**
 * Lets the stages of an unlock under way run, one per tick.
 */
function runStages(TabbedViewer $viewer): void
{
    for ($i = 0; $i < 10 && $viewer->lockScreen()?->isBusy(); $i++) {
        $viewer->tick();
    }
}

/**
 * As if the last key press was this many seconds ago.
 */
function idleFor(TabbedViewer $viewer, int $seconds): void
{
    (new ReflectionProperty(TabbedViewer::class, 'lastInputAt'))->setValue($viewer, microtime(true) - $seconds);
}

/**
 * As if what is on the Review tab (the active one) has been there for a while.
 */
function looked(TabbedViewer $viewer): void
{
    (new ReflectionProperty(ReviewTab::class, 'changedAt'))->setValue($viewer->activeTab()->tab, 0.0);
}

/**
 * Reads the recovery key a screen shows, and types its end to go on, as the user does after writing it down.
 */
function typeRecoveryKey(TabbedViewer $viewer): string
{
    preg_match('/[0-9A-F]{8}(-[0-9A-F]{8}){7}/', Render::text($viewer->build(), 140, 40), $found);
    expect($found)->not->toBe([], 'the whole key is on screen');
    Keys::type($viewer, strtolower(substr($found[0], -8)));
    Keys::press($viewer, KeyCode::Enter);

    return $found[0];
}
