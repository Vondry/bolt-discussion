<?php

declare(strict_types=1);

namespace Bolt\Discussion;

/**
 * The key of a discussion. It is part of the API's URLs, so it is limited to characters that
 * need no encoding there.
 */
final class DiscussionReference
{
    /**
     * The rule as a route requirement.
     */
    public const PATTERN = '[A-Za-z0-9_.:-]{1,191}';

    public const RULE = '1 to 191 letters without accents, digits, and the characters _ . : -';

    public static function isValid(string $reference): bool
    {
        return preg_match('/\A' . self::PATTERN . '\z/D', $reference) === 1;
    }
}
