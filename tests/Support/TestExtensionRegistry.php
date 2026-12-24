<?php

declare(strict_types=1);

namespace Bolt\Discussion\Tests\Support;

use Bolt\Discussion\Extension;
use Bolt\Extension\ExtensionInterface;
use Bolt\Extension\ExtensionRegistry;
use Illuminate\Support\Collection;

final class TestExtensionRegistry extends ExtensionRegistry
{
    /**
     * @param array<string, mixed> $config
     */
    public function __construct(
        private readonly array $config
    ) {
    }

    public function getExtension(string $name): ExtensionInterface
    {
        return new class($this->config) extends Extension {
            /**
             * @param array<string, mixed> $values
             */
            public function __construct(
                private readonly array $values
            ) {
            }

            /**
             * @return Collection<string, mixed>
             */
            public function getConfig(): Collection
            {
                return new Collection($this->values);
            }
        };
    }
}
