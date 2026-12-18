<?php

declare(strict_types=1);

namespace App\SecureNotes\Server\Access;

use InvalidArgumentException;

/**
 * How long an access token lasts: one of the default choices (8h, 1d) or a free value such as 90m, 3h, 2d or 1w.
 * There is no maximum (user's decision).
 */
final readonly class AccessDuration
{
    public const array DEFAULTS = ['8h', '1d'];

    private const array UNITS = ['m' => 60, 'h' => 3600, 'd' => 86400, 'w' => 604800];

    private const array NAMES = ['m' => 'minute', 'h' => 'hour', 'd' => 'day', 'w' => 'week'];

    private function __construct(
        public int $seconds,
        public string $value,
    ) {}

    /**
     * @throws InvalidArgumentException
     */
    public static function parse(string $input): self
    {
        $value = strtolower(str_replace(' ', '', trim($input)));

        throw_if(preg_match('/^([1-9][0-9]{0,4})(m|h|d|w)$/', $value, $match) !== 1, InvalidArgumentException::class, "Argument 'duration' must be 8h, 1d or a value such as 90m, 3h, 2d or 1w.");

        return new self((int) $match[1] * self::UNITS[$match[2]], $match[1].$match[2]);
    }

    /**
     * Like "8 hours" or "1 day".
     */
    public function label(): string
    {
        $number = (int) substr($this->value, 0, -1);
        $name = self::NAMES[substr($this->value, -1)];

        return $number.' '.$name.($number === 1 ? '' : 's');
    }
}
