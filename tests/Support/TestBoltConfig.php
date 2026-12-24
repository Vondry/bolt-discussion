<?php

declare(strict_types=1);

namespace Bolt\Discussion\Tests\Support;

use Bolt\Configuration\Config;

final class TestBoltConfig extends Config
{
    /**
     * @param array<string, mixed> $values by path, e.g. `general/maintenance_mode`
     */
    public function __construct(
        private readonly array $values
    ) {
    }

    public function get(string $path, mixed $default = null): mixed
    {
        return $this->values[$path] ?? $default;
    }
}
