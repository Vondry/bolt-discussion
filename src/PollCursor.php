<?php

declare(strict_types=1);

namespace Bolt\Discussion;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Where a poll continues: at the time of the last change it has seen, and within one second at
 * the id. For the client it is an opaque string.
 */
final readonly class PollCursor
{
    /**
     * Seconds that two polls overlap, for changes that are saved while the first one is
     * answered. The client keeps comments by id, so seeing one twice does no harm.
     */
    private const OVERLAP = 2;

    public function __construct(
        public DateTimeImmutable $time,
        public int $id = 0,
    ) {
    }

    /**
     * For everything that changes from now on.
     */
    public static function now(): self
    {
        return new self(new DateTimeImmutable('-' . self::OVERLAP . ' seconds'));
    }

    public static function parse(string $cursor): ?self
    {
        if (preg_match('/\A(\d{1,11})\.(\d{1,18})\z/', $cursor, $match) !== 1) {
            return null;
        }

        // Doctrine writes and compares dates in the time zone of the object, and the entity
        // uses PHP's.
        $time = (new DateTimeImmutable('@' . $match[1]))->setTimezone(new DateTimeZone(date_default_timezone_get()));

        return new self($time, (int) $match[2]);
    }

    public function toString(): string
    {
        return $this->time->getTimestamp() . '.' . $this->id;
    }
}
