<?php

declare(strict_types=1);

namespace Bolt\Discussion\Service;

use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\FlockStore;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\CacheStorage;

/**
 * Lightweight spam heuristics and rate limits for anonymous submissions.
 */
class SpamChecker
{
    public function __construct(
        private readonly DiscussionConfig $config,
        private readonly CacheItemPoolInterface $cache,
        private readonly LoggerInterface $logger,
        #[Autowire(param: 'kernel.cache_dir')]
        private readonly string $cacheDir,
    ) {
    }

    /**
     * A filled honeypot field is a strong bot signal.
     */
    public function isHoneypotTripped(?string $honeypotValue): bool
    {
        return is_string($honeypotValue) && preg_match('/\S/u', $honeypotValue) !== 0;
    }

    /**
     * Whether the text matches the configured spam regex, or null when the regex cannot answer
     * that: it is malformed, or gives up on this text.
     */
    public function matchesSpamRegex(string $text): ?bool
    {
        $pattern = $this->config->spamRegex();
        if ($pattern === '') {
            return false;
        }

        error_clear_last();
        $result = @preg_match($pattern, $text);
        if ($result === false) {
            $this->logger->warning('bolt-discussion: `spam_regex` does not work ({error}); the comment waits for approval.', [
                'error' => error_get_last()['message'] ?? preg_last_error_msg(),
            ]);

            return null;
        }

        return $result === 1;
    }

    /**
     * Counts an anonymous comment of this visitor. Returns null if it is within the limit, or
     * the seconds to wait. Visitors without a key share one limit.
     *
     * @phpstan-impure
     */
    public function commentRetryAfter(?string $visitorKey): ?int
    {
        return $this->retryAfter('comment', 'fixed_window', 1, $this->config->rateLimitSeconds(), $visitorKey);
    }

    /**
     * Counts an anonymous reaction request of this visitor, whether it adds or removes one.
     * Reactions are de-duplicated by a client-supplied token, so this limit is what actually
     * prevents reaction-count inflation. Returns null if it is within the limit, or the seconds
     * to wait.
     *
     * @phpstan-impure
     */
    public function reactionRetryAfter(?string $visitorKey): ?int
    {
        return $this->retryAfter(
            'reaction',
            'sliding_window',
            $this->config->reactionRateLimit(),
            $this->config->reactionRateLimitSeconds(),
            $visitorKey
        );
    }

    private function retryAfter(string $name, string $policy, int $limit, int $seconds, ?string $visitorKey): ?int
    {
        if ($limit <= 0 || $seconds <= 0) {
            return null;
        }

        if ($visitorKey === null) {
            $this->logger->warning('bolt-discussion: the server gives no IP address of the visitor, so all visitors share one limit. Configure `framework.trusted_proxies`.');
            $visitorKey = 'unknown';
        }

        // Built here because the limits come from the extension's own configuration.
        $limiter = (new RateLimiterFactory(
            [
                'id' => 'bolt_discussion_' . $name,
                'policy' => $policy,
                'limit' => $limit,
                'interval' => $seconds . ' seconds',
            ],
            new CacheStorage($this->cache)
        ))->create($visitorKey);

        // Counted under a lock and before anything is stored, so parallel requests can't all
        // pass. The store never deletes its files, so visitors share 256 of them: a file for each
        // would keep the hash of their address.
        $lock = (new LockFactory(new FlockStore($this->cacheDir . '/bolt-discussion')))
            ->createLock('limit-' . mb_substr(hash('xxh128', $visitorKey), 0, 2));
        $lock->acquire(true);
        try {
            $result = $limiter->consume();
        } finally {
            $lock->release();
        }

        if ($result->isAccepted()) {
            return null;
        }

        // Rounding can make it a second more than the whole window.
        return min($seconds, max(1, $result->getRetryAfter()->getTimestamp() - time()));
    }
}
