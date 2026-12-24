<?php

declare(strict_types=1);

namespace Bolt\Discussion\Tests\Support;

use Psr\Container\ContainerInterface;
use RuntimeException;

/**
 * The services AbstractController fetches by name.
 */
final readonly class ControllerLocator implements ContainerInterface
{
    /**
     * @param array<string, object> $services
     */
    public function __construct(
        private array $services
    ) {
    }

    public function get(string $id): object
    {
        return $this->services[$id] ?? throw new RuntimeException('Unknown service ' . $id);
    }

    public function has(string $id): bool
    {
        return isset($this->services[$id]);
    }
}
