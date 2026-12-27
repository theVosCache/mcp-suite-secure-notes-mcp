<?php

declare(strict_types=1);

namespace App\SecureNotes\Exceptions;

use RuntimeException;

/**
 * The hardware key could not be used right now. The message is meant for the user.
 */
class HardwareKeyUnavailable extends RuntimeException
{
    /**
     * @param  bool  $pinRefused  the key refused the PIN: the same PIN must not be tried again, a key allows only a few
     */
    public function __construct(string $message, public readonly bool $pinRefused = false)
    {
        parent::__construct($message);
    }

    public static function toolsMissing(string $tools): self
    {
        return new self("Hardware keys need libfido2 ({$tools} not found). Install it with: brew install libfido2");
    }

    public static function noDevice(): self
    {
        return new self('No security key found. Plug in your key and try again.');
    }

    public static function timedOut(): self
    {
        return new self('The key was not touched in time.');
    }

    public static function wrongKey(): self
    {
        return new self('This is not the key that was set up for this project, or the PIN was wrong.');
    }

    public static function wrongPin(): self
    {
        return new self('Wrong PIN for the hardware key. Try again.', true);
    }

    public static function pinBlocked(): self
    {
        return new self('The key has blocked its PIN after too many wrong tries. Unplug it, plug it in again and retry; if it stays blocked it has to be reset.', true);
    }

    public static function failed(string $detail = ''): self
    {
        return new self('The hardware key could not be used'.($detail === '' ? '.' : ': '.$detail));
    }
}
