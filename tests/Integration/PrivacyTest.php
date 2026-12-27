<?php

declare(strict_types=1);

namespace Bolt\Discussion\Tests\Integration;

use Bolt\Discussion\Command\PurgeCommand;
use Bolt\Discussion\Entity\DiscussionReaction;
use Bolt\Discussion\Enum\CommentStatus;
use Bolt\Discussion\Service\DiscussionManager;
use Bolt\Discussion\Tests\Support\TestApp;
use Bolt\Discussion\Twig\DiscussionExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpFoundation\Request;

/**
 * What the extension stores about visitors, and for how long.
 */
class PrivacyTest extends TestCase
{
    public function testDeletingACommentLeavesNothingOfItInTheDatabase(): void
    {
        $app = new TestApp();
        $root = $app->comment('My phone number is 123', author: 'Alice Private');
        $app->comment('Call me too', parent: $root, author: 'Bob Private');
        $kept = $app->comment('Stays');
        $app->save((new DiscussionReaction())->setComment($root)->setEmoji('👍')->setVisitorToken('anon:x'));

        $app->get(DiscussionManager::class)->deleteComment($root);

        $connection = $app->em->getConnection();
        $dump = json_encode($connection->fetchAllAssociative('SELECT * FROM bolt_discussion_comment'), JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString('Private', $dump);
        self::assertStringNotContainsString('123', $dump);
        self::assertStringNotContainsString('Call me', $dump);
        self::assertStringContainsString('Stays', $dump);
        self::assertSame([], $connection->fetchAllAssociative('SELECT * FROM bolt_discussion_reaction'));
        self::assertNotNull($kept->getId());
    }

    public function testPurgeCommandRemovesWhatOlderVersionsLeftBehind(): void
    {
        $app = new TestApp(databaseUrl: TestApp::databaseUrl());
        $deleted = $app->comment('Old secret', status: CommentStatus::Deleted);
        $app->comment('Reply to it', parent: $deleted, status: CommentStatus::Deleted);
        $kept = $app->comment('Stays');
        $app->save((new DiscussionReaction())->setComment($kept)->setEmoji('👍')->setVisitorToken('anon:x'));
        $connection = $app->em->getConnection();
        $connection->executeStatement("UPDATE bolt_discussion_comment SET ip_hash = 'hash'");
        $connection->executeStatement("UPDATE bolt_discussion_reaction SET ip_hash = 'hash'");

        $tester = new CommandTester($app->get(PurgeCommand::class));
        self::assertSame(0, $tester->execute([]));

        self::assertSame([['body' => 'Stays', 'ip_hash' => null]], $connection->fetchAllAssociative('SELECT body, ip_hash FROM bolt_discussion_comment'));
        self::assertSame([null], $connection->fetchFirstColumn('SELECT ip_hash FROM bolt_discussion_reaction'));
        self::assertStringContainsString('2', $tester->getDisplay());
    }

    public function testPurgeCommandKeepsADeletedCommentThatStillHasReplies(): void
    {
        $app = new TestApp(databaseUrl: TestApp::databaseUrl());
        $answered = $app->comment('Deleted, but answered', status: CommentStatus::Deleted);
        $app->comment('Deleted reply', parent: $answered, status: CommentStatus::Deleted);
        $app->comment('Visible reply', parent: $answered);
        $app->comment('Deleted', status: CommentStatus::Deleted);

        self::assertSame(0, (new CommandTester($app->get(PurgeCommand::class)))->execute([]));

        self::assertEqualsCanonicalizing(
            ['Deleted, but answered', 'Visible reply'],
            $app->em->getConnection()->fetchFirstColumn('SELECT body FROM bolt_discussion_comment')
        );
    }

    public function testReadingADiscussionSetsNoCookie(): void
    {
        $app = new TestApp();
        $app->comment('Hello');
        $app->enter(Request::create('/'));
        $html = $app->get(DiscussionExtension::class)->render($app->twig, 'demo');
        self::assertSame(1, preg_match('/data-list-url="([^"]+)"/', $html, $match));
        $url = html_entity_decode($match[1]);

        foreach ([$url, $url . (str_contains($url, '?') ? '&' : '?') . 'since=0&sync_ids=1'] as $request) {
            $response = $app->api()->list('demo', $app->enter(Request::create($request)));
            self::assertSame(200, $response->getStatusCode());
            self::assertSame([], $response->headers->getCookies());
        }
    }

    public function testFirstReactionSetsTheCookieAndIsRecognisedLater(): void
    {
        $app = new TestApp(['require_signed_reference' => false]);
        $comment = $app->comment('Hello');

        $cookies = $app->api()->reaction($comment, $app->post('/x', ['emoji' => '👍']))->headers->getCookies();
        self::assertCount(1, $cookies);
        self::assertSame('bd_visitor', $cookies[0]->getName());

        $app = $this->withSameDatabase($app);
        $list = $app->api()->list('demo', $app->enter(Request::create('/x', cookies: ['bd_visitor' => $cookies[0]->getValue()])));
        self::assertStringContainsString('"mine":true', (string) $list->getContent());
    }

    public function testIdSentByAnOldScriptIsIgnored(): void
    {
        $app = new TestApp(['require_signed_reference' => false]);
        $comment = $app->comment('Hello');
        $id = str_repeat('c', 32);

        $cookies = $app->api()->reaction($comment, $app->post('/x', ['emoji' => '👍'], headers: ['X-BD-Visitor' => $id]))->headers->getCookies();

        self::assertCount(1, $cookies);
        self::assertNotSame($id, $cookies[0]->getValue());
    }

    /**
     * The next request in PHP-FPM: new services, the same data.
     */
    private function withSameDatabase(TestApp $app): TestApp
    {
        $next = new TestApp(['require_signed_reference' => false]);
        foreach (['bolt_discussion_comment', 'bolt_discussion_reaction'] as $table) {
            foreach ($app->em->getConnection()->fetchAllAssociative('SELECT * FROM ' . $table) as $row) {
                $next->em->getConnection()->insert($table, $row);
            }
        }

        return $next;
    }
}
