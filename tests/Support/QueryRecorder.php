<?php

declare(strict_types=1);

namespace Bolt\Discussion\Tests\Support;

use Psr\Log\AbstractLogger;
use Stringable;

/**
 * Collects the SQL that Doctrine's logging middleware reports.
 */
final class QueryRecorder extends AbstractLogger
{
    /** @var list<string> */
    public array $sql = [];

    public function log($level, string|Stringable $message, array $context = []): void
    {
        if (is_string($context['sql'] ?? null)) {
            $this->sql[] = $context['sql'];
        }
    }

    /**
     * @return list<string> the queries that $callback runs
     */
    public function during(callable $callback): array
    {
        $before = count($this->sql);
        $callback();

        return array_slice($this->sql, $before);
    }
}
