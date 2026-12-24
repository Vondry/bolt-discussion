<?php

declare(strict_types=1);

namespace Bolt\Discussion\Tests\Support;

use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

/**
 * Hands out one fixed token and counts how often it is asked for: a real manager starts a
 * session each time.
 */
final class RecordingCsrfTokenManager implements CsrfTokenManagerInterface
{
    public const TOKEN = 'valid-token';

    public int $issued = 0;

    public function getToken(string $tokenId): CsrfToken
    {
        ++$this->issued;

        return new CsrfToken($tokenId, self::TOKEN);
    }

    public function refreshToken(string $tokenId): CsrfToken
    {
        return $this->getToken($tokenId);
    }

    public function removeToken(string $tokenId): ?string
    {
        return null;
    }

    public function isTokenValid(CsrfToken $token): bool
    {
        return $token->getValue() === self::TOKEN;
    }
}
