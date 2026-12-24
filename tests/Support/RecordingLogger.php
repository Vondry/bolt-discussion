<?php

declare(strict_types=1);

namespace Bolt\Discussion\Tests\Support;

use Psr\Log\AbstractLogger;
use Stringable;

final class RecordingLogger extends AbstractLogger
{
    /** @var list<string> "level: message" */
    public array $records = [];

    public function log($level, string|Stringable $message, array $context = []): void
    {
        $this->records[] = (is_string($level) ? $level : '') . ': ' . $message;
    }
}
