<?php

declare(strict_types=1);

namespace Bolt\Discussion\Tests\Service;

use Bolt\Discussion\Service\DiscussionConfig;
use Bolt\Discussion\Service\SpamChecker;
use Bolt\Discussion\Tests\Support\RecordingLogger;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Filesystem\Filesystem;

class SpamCheckerTest extends TestCase
{
    private readonly RecordingLogger $logger;

    protected function setUp(): void
    {
        $this->logger = new RecordingLogger();
    }

    public function testHoneypotDetection(): void
    {
        $checker = $this->checker();

        self::assertTrue($checker->isHoneypotTripped('http://spam'));
        self::assertFalse($checker->isHoneypotTripped(''));
        self::assertFalse($checker->isHoneypotTripped('   '));
        self::assertFalse($checker->isHoneypotTripped(null));
    }

    public function testSpamRegexMatching(): void
    {
        $checker = $this->checker(spamRegex: '/casino|viagra/i');

        self::assertTrue($checker->matchesSpamRegex('Best CASINO deals'));
        self::assertFalse($checker->matchesSpamRegex('A normal comment'));
    }

    public function testEmptyRegexNeverMatches(): void
    {
        self::assertFalse($this->checker(spamRegex: '')->matchesSpamRegex('anything at all'));
    }

    public function testBrokenRegexIsLoggedInsteadOfCountingAsClean(): void
    {
        self::assertNull($this->checker(spamRegex: 'viagra')->matchesSpamRegex('buy viagra'));
        self::assertCount(1, $this->logger->records);
        self::assertStringStartsWith('warning: ', $this->logger->records[0]);
    }

    public function testCommentLimitDisabledWhenZero(): void
    {
        $checker = $this->checker(rateLimitSeconds: 0);

        self::assertNull($checker->commentRetryAfter('abc'));
        self::assertNull($checker->commentRetryAfter('abc'));
    }

    public function testSecondCommentHasToWait(): void
    {
        $checker = $this->checker(rateLimitSeconds: 30);

        self::assertNull($checker->commentRetryAfter('abc'));
        $wait = $checker->commentRetryAfter('abc');
        self::assertNotNull($wait);
        self::assertGreaterThan(25, $wait);
        self::assertLessThanOrEqual(30, $wait);
        self::assertNull($checker->commentRetryAfter('def'), 'Another visitor has a limit of their own.');
    }

    public function testUnknownVisitorsShareOneCommentLimit(): void
    {
        $checker = $this->checker(rateLimitSeconds: 30);

        self::assertNull($checker->commentRetryAfter(null));
        self::assertNotNull($checker->commentRetryAfter(null));
        self::assertNull($checker->commentRetryAfter('abc'), 'A visitor with an address has a limit of their own.');
    }

    public function testReactionLimitDisabledWhenZero(): void
    {
        $checker = $this->checker(reactionRateLimit: 0);

        self::assertNull($checker->reactionRetryAfter('abc'));
        self::assertNull($checker->reactionRetryAfter('abc'));
    }

    public function testUnknownVisitorsShareOneReactionLimit(): void
    {
        $checker = $this->checker(reactionRateLimit: 1);

        self::assertNull($checker->reactionRetryAfter(null));
        self::assertNotNull($checker->reactionRetryAfter(null));
    }

    public function testDisabledLimitDoesNotCareAboutTheAddress(): void
    {
        $checker = $this->checker(rateLimitSeconds: 0);

        self::assertNull($checker->commentRetryAfter(null));
        self::assertNull($checker->commentRetryAfter(null));
        self::assertSame([], $this->logger->records);
    }

    public function testLockFilesDoNotGrowWithTheVisitorsAndDoNotNameThem(): void
    {
        $directory = sys_get_temp_dir() . '/bolt-discussion-' . bin2hex(random_bytes(6));
        $checker = $this->checker(cacheDir: $directory);
        $visitors = [];
        for ($i = 0; $i < 600; ++$i) {
            $visitors[] = hash_hmac('sha256', (string) $i, 'secret');
            $checker->commentRetryAfter($visitors[$i]);
            $checker->reactionRetryAfter($visitors[$i]);
        }

        $files = glob($directory . '/bolt-discussion/*');
        (new Filesystem())->remove($directory);

        self::assertIsArray($files);
        self::assertNotSame([], $files);
        self::assertLessThanOrEqual(256, count($files));
        $names = implode("\n", $files);
        foreach ($visitors as $visitor) {
            self::assertStringNotContainsString(mb_substr($visitor, 0, 8), $names);
        }
    }

    public function testReactionsAreRefusedAboveTheLimit(): void
    {
        $checker = $this->checker(reactionRateLimit: 3);

        for ($i = 0; $i < 3; ++$i) {
            self::assertNull($checker->reactionRetryAfter('abc'));
        }
        self::assertNotNull($checker->reactionRetryAfter('abc'));
        self::assertNull($checker->commentRetryAfter('abc'), 'Comments are counted separately.');
    }

    private function checker(string $spamRegex = '', int $rateLimitSeconds = 10, int $reactionRateLimit = 20, ?string $cacheDir = null): SpamChecker
    {
        $config = self::createStub(DiscussionConfig::class);
        $config->method('spamRegex')->willReturn($spamRegex);
        $config->method('rateLimitSeconds')->willReturn($rateLimitSeconds);
        $config->method('reactionRateLimit')->willReturn($reactionRateLimit);
        $config->method('reactionRateLimitSeconds')->willReturn(60);

        return new SpamChecker($config, new ArrayAdapter(), $this->logger, $cacheDir ?? sys_get_temp_dir() . '/bolt-discussion-tests');
    }
}
