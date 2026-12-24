<?php

declare(strict_types=1);

namespace Bolt\Discussion\Tests\Integration;

use Bolt\Discussion\Tests\Support\TestApp;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A mistake in the moderation settings must never publish more than a correct value would.
 */
class ModerationSettingsTest extends TestCase
{
    /**
     * @return iterable<string, array{array<string, mixed>, string, string, string, bool}>
     */
    public static function settings(): iterable
    {
        yield 'auto' => [['moderation' => 'auto'], 'Hi', 'Jo', 'published', false];
        yield 'queue' => [['moderation' => 'queue'], 'Hi', 'Jo', 'pending', false];
        yield 'other case' => [['moderation' => 'Queue'], 'Hi', 'Jo', 'pending', false];
        yield 'typo' => [['moderation' => 'queu'], 'Hi', 'Jo', 'pending', true];
        yield 'pattern matches the text' => [['spam_regex' => '/viagra/i'], 'Buy Viagra', 'Jo', 'spam', false];
        yield 'pattern matches the name' => [['spam_regex' => '/viagra/i'], 'Hi', 'Viagra shop', 'spam', false];
        yield 'pattern without delimiters' => [['spam_regex' => 'viagra'], 'buy viagra', 'Jo', 'pending', true];
        yield 'pattern that gives up' => [['spam_regex' => '/(a+)+$/'], str_repeat('a', 60) . '!', 'Jo', 'pending', true];
    }

    /**
     * @param array<string, mixed> $config
     */
    #[DataProvider('settings')]
    public function testStatusOfAnAnonymousComment(array $config, string $body, string $name, string $status, bool $logged): void
    {
        $jit = ini_set('pcre.jit', '0');
        try {
            $app = new TestApp($config + ['require_signed_reference' => false]);
            $app->api()->create('demo', $app->post('/x', ['body' => $body, 'authorName' => $name]));
        } finally {
            ini_set('pcre.jit', (string) $jit);
        }

        self::assertSame($status, $app->em->getConnection()->fetchOne('SELECT status FROM bolt_discussion_comment'));
        self::assertSame($logged, $app->logger->records !== [], implode("\n", $app->logger->records));
    }
}
