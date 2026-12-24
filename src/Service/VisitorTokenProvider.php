<?php

declare(strict_types=1);

namespace Bolt\Discussion\Service;

use Bolt\Entity\User;
use DateTimeImmutable;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Identifies the current visitor for reaction de-duplication:
 *  - logged-in Bolt users are identified by "user:<id>"
 *  - anonymous visitors get an opaque, long-lived "bd_visitor" cookie token with their first
 *    reaction, not for reading a page
 */
class VisitorTokenProvider implements ResetInterface
{
    private const COOKIE_NAME = 'bd_visitor';

    private ?string $token = null;
    private ?string $issuedAnonymousToken = null;

    public function __construct(
        private readonly RequestStack $requestStack,
        private readonly Security $security,
    ) {
    }

    /**
     * The token of a visitor who has one, or null: such a visitor cannot have reactions yet.
     */
    public function getExistingToken(): ?string
    {
        if ($this->token !== null) {
            return $this->token;
        }

        $user = $this->security->getUser();
        if ($user instanceof User) {
            return $this->token = 'user:' . $user->getId();
        }

        // Anonymous visitors are identified by a 32-char hex id, namespaced under "anon:" so a
        // forged value can never collide with the "user:<id>" namespace and impersonate a
        // logged-in user's bucket.
        $cookie = $this->requestStack->getCurrentRequest()?->cookies->get(self::COOKIE_NAME);
        if (is_string($cookie) && $this->isValidId($cookie)) {
            return $this->token = 'anon:' . $cookie;
        }

        return null;
    }

    /**
     * The visitor's token; a new visitor gets one, which applyCookie() sends.
     */
    public function getToken(): string
    {
        $token = $this->getExistingToken();
        if ($token !== null) {
            return $token;
        }

        $this->issuedAnonymousToken = bin2hex(random_bytes(16));

        return $this->token = 'anon:' . $this->issuedAnonymousToken;
    }

    /**
     * Forgets the visitor after the request, in processes that handle more than one.
     */
    public function reset(): void
    {
        $this->token = null;
        $this->issuedAnonymousToken = null;
    }

    /**
     * Persist a freshly-issued anonymous token onto the response, if any. No-op
     * for logged-in users or returning visitors.
     */
    public function applyCookie(Response $response): void
    {
        if ($this->issuedAnonymousToken === null) {
            return;
        }

        $request = $this->requestStack->getCurrentRequest();
        $secure = $request?->isSecure();
        $response->headers->setCookie(
            Cookie::create(self::COOKIE_NAME, $this->issuedAnonymousToken)
                ->withExpires(new DateTimeImmutable('+1 year'))
                ->withSecure($secure !== false)
                ->withHttpOnly(true)
                ->withSameSite(Cookie::SAMESITE_LAX)
        );
    }

    private function isValidId(string $value): bool
    {
        return preg_match('/\A[a-f0-9]{32}\z/', $value) === 1;
    }

    public function isLoggedIn(): bool
    {
        return $this->security->getUser() instanceof User;
    }

    /**
     * Whether the current user may moderate (delete / approve / see pending).
     * Requires an editor-level Bolt role, matching the backend admin screen.
     */
    public function isModerator(): bool
    {
        return $this->security->isGranted('ROLE_EDITOR');
    }

    public function getUser(): ?User
    {
        $user = $this->security->getUser();

        return $user instanceof User ? $user : null;
    }
}
