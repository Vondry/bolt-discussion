<?php

declare(strict_types=1);

namespace Bolt\Discussion\Tests\Support;

use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Security\Core\Authorization\AccessDecision;
use Symfony\Component\Security\Core\User\UserInterface;

final class TestSecurity extends Security
{
    /**
     * @param list<string> $granted
     */
    public function __construct(
        private readonly ?UserInterface $user,
        private readonly array $granted,
    ) {
    }

    public function getUser(): ?UserInterface
    {
        return $this->user;
    }

    public function isGranted(mixed $attributes, mixed $subject = null, ?AccessDecision $accessDecision = null): bool
    {
        return in_array($attributes, $this->granted, true);
    }
}
