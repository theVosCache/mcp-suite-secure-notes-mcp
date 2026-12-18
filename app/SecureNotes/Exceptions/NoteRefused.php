<?php

declare(strict_types=1);

namespace App\SecureNotes\Exceptions;

use InvalidArgumentException;

/**
 * The fixed checks refused what an AI wrote (a secret, text that steers an AI, an exact duplicate): nothing was
 * stored. The message says why, for the AI.
 */
final class NoteRefused extends InvalidArgumentException {}
