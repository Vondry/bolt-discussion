<?php

declare(strict_types=1);

namespace Bolt\Discussion\Tests\Integration;

use Bolt\Discussion\Service\VisitorTokenProvider;
use Bolt\Discussion\Tests\Support\TestApp;
use PHPUnit\Framework\TestCase;

/**
 * Different emoji are different reactions, on every database. Runs on SQLite, and on the empty
 * database of TEST_DATABASE_URL if that is set.
 */
class EmojiTest extends TestCase
{
    public function testEachEmojiIsAReactionOfItsOwn(): void
    {
        $url = getenv('TEST_DATABASE_URL');
        $app = new TestApp([
            'require_signed_reference' => false,
        ], databaseUrl: is_string($url) && $url !== '' ? $url : null);
        $comment = $app->comment('Hello');
        $react = static function (string $emoji, string $visitor) use ($app, $comment): mixed {
            $response = $app->api()->reaction($comment, $app->post('/x', ['emoji' => $emoji], cookies: ['bd_visitor' => str_repeat($visitor, 32)]));
            $app->get(VisitorTokenProvider::class)->reset();

            return json_decode((string) $response->getContent(), true);
        };

        // One visitor, two emoji: the second click must not take back the first.
        self::assertSame(['commentId' => $comment->getId(), 'emoji' => '👍', 'count' => 1, 'mine' => true], $react('👍', 'a'));
        self::assertSame(['commentId' => $comment->getId(), 'emoji' => '😂', 'count' => 1, 'mine' => true], $react('😂', 'a'));
        self::assertSame(['commentId' => $comment->getId(), 'emoji' => '😂', 'count' => 2, 'mine' => true], $react('😂', 'b'));

        $rows = $app->em->getConnection()->fetchAllKeyValue('SELECT emoji, COUNT(*) FROM bolt_discussion_reaction GROUP BY emoji ORDER BY COUNT(*)');
        self::assertEquals(['👍' => 1, '😂' => 2], $rows);
    }
}
