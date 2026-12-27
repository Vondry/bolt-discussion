<?php

declare(strict_types=1);

namespace Bolt\Discussion\Tests\Integration;

use Bolt\Discussion\Entity\DiscussionComment;
use Bolt\Discussion\Entity\DiscussionReaction;
use Bolt\Discussion\Enum\CommentStatus;
use Bolt\Discussion\Service\DiscussionManager;
use Bolt\Discussion\Tests\Support\TestApp;
use Bolt\Discussion\Twig\DiscussionExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * Reading a discussion: the first page, more replies, and what a poll reports.
 */
class ThreadTest extends TestCase
{
    private const UNSIGNED = ['require_signed_reference' => false];

    public function testRepliesOfOneCommentAreLoadedInPages(): void
    {
        $app = new TestApp(self::UNSIGNED);
        $root = $app->comment('Popular');
        $replies = [];
        for ($i = 1; $i <= 45; ++$i) {
            $replies[] = (int) $app->comment('Reply ' . $i, parent: $root)->getId();
        }
        $quiet = $app->comment('Quiet');
        $app->comment('Only reply', parent: $quiet);

        $page = $this->get($app, '/x');
        $loaded = $this->ids($page, (int) $root->getId());
        self::assertSame(array_slice($replies, 0, 20), $loaded, 'The oldest replies come first.');
        $rootData = $this->comments($page)[(int) $root->getId()];
        self::assertSame(45, $rootData['replyCount'] ?? null);
        self::assertSame($replies[19], $rootData['moreRepliesAfter'] ?? null);
        $quietData = $this->comments($page)[(int) $quiet->getId()];
        self::assertSame(1, $quietData['replyCount'] ?? null);
        self::assertNull($quietData['moreRepliesAfter'] ?? null);

        $second = $this->get($app, sprintf('/x?replies_of=%d&after=%d', $root->getId(), $replies[19]));
        self::assertSame(array_slice($replies, 20, 20), array_keys($this->comments($second)));
        self::assertSame($replies[39], $second['moreRepliesAfter'] ?? null);

        $last = $this->get($app, sprintf('/x?replies_of=%d&after=%d', $root->getId(), $replies[39]));
        self::assertSame(array_slice($replies, 40), array_keys($this->comments($last)));
        self::assertNull($last['moreRepliesAfter'] ?? null);
    }

    public function testRepliesAreLimitedForThePageAndNoneIsLost(): void
    {
        $app = new TestApp(self::UNSIGNED, databaseUrl: TestApp::databaseUrl());
        $this->popularComments($app, 10, 25);

        $page = $this->get($app, '/x');
        $comments = $this->comments($page);
        self::assertLessThanOrEqual(10 + 60, count($comments));

        foreach (array_filter($comments, static fn (array $comment): bool => $comment['parentId'] === null) as $rootId => $root) {
            self::assertSame(25, $root['replyCount'] ?? null);
            $bodies = array_column(array_filter($comments, static fn (array $comment): bool => $comment['parentId'] === $rootId), 'body');
            self::assertGreaterThanOrEqual(3, count($bodies));
            $after = $root['moreRepliesAfter'] ?? null;
            while (is_int($after)) {
                $more = $this->get($app, sprintf('/x?replies_of=%d&after=%d', $rootId, $after));
                $bodies = [...$bodies, ...array_column($this->comments($more), 'body')];
                $after = $more['moreRepliesAfter'] ?? null;
            }
            self::assertSame(array_map(static fn (int $i): string => 'Reply ' . $i, range(1, 25)), $bodies);
        }
    }

    public function testNumberOfQueriesDoesNotGrowWithPopularComments(): void
    {
        $count = [];
        foreach ([2, 10] as $popular) {
            $app = new TestApp(self::UNSIGNED);
            $this->popularComments($app, $popular, 25);
            $count[$popular] = count($app->queries->during(fn (): array => $this->get($app, '/x')));
        }

        self::assertSame($count[2], $count[10]);
    }

    public function testClientCannotAskForMoreThanThePageSizeOfTheSite(): void
    {
        $app = new TestApp(self::UNSIGNED + ['page_size' => 3]);
        for ($i = 1; $i <= 5; ++$i) {
            $app->comment('Root ' . $i);
        }

        $large = $this->get($app, '/x?per_page=100');
        self::assertSame([5, 4, 3], array_keys($this->comments($large)));
        self::assertTrue($large['hasMore'] ?? null);
        self::assertSame(3, $large['nextBefore'] ?? null);
        self::assertSame([5, 4], array_keys($this->comments($this->get($app, '/x?per_page=2'))));
        self::assertSame([2, 1], array_keys($this->comments($this->get($app, '/x?per_page=100&before=3'))));
    }

    public function testRepliesOfAnotherDiscussionAreNotServed(): void
    {
        $app = new TestApp(self::UNSIGNED);
        $root = $app->comment('Elsewhere', 'other');
        $app->comment('Hidden reply', 'other', $root);

        self::assertSame([], $this->comments($this->get($app, sprintf('/x?replies_of=%d&after=0', $root->getId()))));
    }

    public function testPageOfAPopularCommentStaysSmall(): void
    {
        $app = new TestApp();
        $root = $app->comment('Popular');
        for ($i = 0; $i < 300; ++$i) {
            $app->em->persist((new DiscussionComment())->setReference('demo')->setParent($root)->setAuthorName('Bob')->setBody('Reply'));
        }
        $app->em->flush();
        $app->enter(Request::create('/'));

        $html = $app->get(DiscussionExtension::class)->render($app->twig, 'demo');

        self::assertLessThan(150 * 1024, mb_strlen($html));
        self::assertStringNotContainsString('bolt-discussion__picker-option', $html, 'The script builds the one open picker.');
    }

    public function testAnonymousPageViewNeedsNoSession(): void
    {
        $app = new TestApp();
        $app->enter(Request::create('/'));
        $html = $app->get(DiscussionExtension::class)->render($app->twig, 'demo');
        self::assertSame(0, $app->csrf->issued, 'A CSRF token starts a session.');
        self::assertStringContainsString('data-csrf-token=""', $html);

        $editor = new TestApp(user: TestApp::user('editor'), granted: ['ROLE_EDITOR']);
        $editor->enter(Request::create('/'));
        self::assertStringContainsString('data-csrf-token="valid-token"', $editor->get(DiscussionExtension::class)->render($editor->twig, 'demo'));
    }

    public function testReactionsAreNotSearchedByIpAddress(): void
    {
        $app = new TestApp(self::UNSIGNED);
        $comment = $app->comment('Hello');

        $queries = $app->queries->during(fn (): JsonResponse => $app->api()->reaction($comment, $app->post('/x', ['emoji' => '👍'])));

        self::assertNotSame([], $queries);
        self::assertSame([], array_values(array_filter($queries, static fn (string $sql): bool => preg_match('/WHERE.*ip_hash/i', $sql) === 1)));
    }

    public function testNumberOfQueriesDoesNotGrowWithTheAuthors(): void
    {
        $count = [];
        foreach ([1, 10] as $authors) {
            $app = new TestApp();
            for ($i = 0; $i < 10; ++$i) {
                $user = TestApp::user('user' . $i, 'face' . $i . '.jpg');
                $app->save($user);
                $comment = $app->comment('Hello', author: 'User ' . $i);
                $comment->setAuthor($i < $authors ? $user : $app->em->find($user::class, 1));
                $app->em->flush();
            }
            $app->em->clear();
            $app->enter(Request::create('/'));

            $page = [];
            $queries = $app->queries->during(function () use ($app, &$page): void {
                $page = $app->get(DiscussionManager::class)->getPage('demo', null, null, false);
            });
            $count[$authors] = count($queries);
            self::assertStringContainsString('face0.jpg', json_encode($page, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        }

        self::assertSame($count[1], $count[10]);
    }

    public function testApprovedCommentReachesAPageThatAlreadyShowsANewerOne(): void
    {
        $app = new TestApp(self::UNSIGNED);
        $first = $app->comment('First', status: CommentStatus::Pending);
        $second = $app->comment('Second', status: CommentStatus::Pending);
        $manager = $app->get(DiscussionManager::class);

        $manager->setStatus($second, CommentStatus::Published);
        $page = $this->get($app, '/x');
        self::assertSame([$second->getId()], array_keys($this->comments($page)));

        $manager->setStatus($first, CommentStatus::Published);
        $poll = $this->get($app, '/x?' . $this->nextPoll($page));

        self::assertArrayHasKey((int) $first->getId(), $this->comments($poll));
    }

    public function testCursorLeavesOutWhatIsOlder(): void
    {
        $app = new TestApp(self::UNSIGNED);
        $old = $app->comment('Old');
        $app->em->getConnection()->executeStatement("UPDATE bolt_discussion_comment SET updated_at = '2020-01-01 10:00:00', created_at = '2020-01-01 10:00:00'");
        $app->em->clear();

        $cursor = $this->cursor($this->get($app, '/x'));
        self::assertSame([], $this->comments($this->get($app, '/x?changes=' . $cursor)));

        $new = $app->comment('New');
        self::assertSame([$new->getId()], array_keys($this->comments($this->get($app, '/x?changes=' . $cursor))));
        self::assertNotNull($old->getId());
    }

    public function testManyChangesOfOneSecondArriveInSeveralPolls(): void
    {
        $app = new TestApp(self::UNSIGNED);
        $cursor = $this->cursor($this->get($app, '/x'));
        for ($i = 0; $i < 230; ++$i) {
            $app->em->persist((new DiscussionComment())->setReference('demo')->setAuthorName('Bob')->setBody('Reply'));
        }
        $app->em->flush();
        $app->em->getConnection()->executeStatement("UPDATE bolt_discussion_comment SET updated_at = '" . date('Y-m-d H:i:s', time() + 60) . "'");
        $app->em->clear();

        $seen = [];
        for ($poll = 0; $poll < 3; ++$poll) {
            $data = $this->get($app, '/x?changes=' . $cursor);
            $seen += $this->comments($data);
            $cursor = $this->cursor($data);
        }

        self::assertCount(230, $seen);
    }

    public function testInvalidCursorIsABadRequest(): void
    {
        $app = new TestApp(self::UNSIGNED);
        foreach (['changes=x', 'changes[]=1', 'changes=99999999999999999999.0', 'replies_of=x&after=0', 'replies_of[]=1'] as $query) {
            $response = $app->api()->list('demo', $app->enter(Request::create('/x?' . $query)));
            self::assertSame(400, $response->getStatusCode(), $query);
        }
    }

    public function testRepliesOfASpamCommentDisappearWithIt(): void
    {
        $app = new TestApp(self::UNSIGNED);
        $root = $app->comment('Root');
        $app->comment('One', parent: $root);
        $app->comment('Two', parent: $root);
        $extension = $app->get(DiscussionExtension::class);
        $manager = $app->get(DiscussionManager::class);
        $page = $this->get($app, '/x');
        self::assertSame(3, $extension->count('demo'));

        $manager->setStatus($root, CommentStatus::Spam);
        self::assertSame(0, $extension->count('demo'));
        self::assertSame([], $this->comments($this->get($app, '/x?since=0')));
        $cursor = $this->cursor($page);
        self::assertSame([], $this->comments($this->get($app, '/x?changes=' . $cursor)));
        self::assertSame([1, 2, 3], $this->get($app, '/x?changes=' . $cursor . '&sync_ids=1,2,3')['removedCommentIds'] ?? null);

        // Long after the replies were written, so only the approval can bring them back to an open page.
        $app->em->getConnection()->executeStatement("UPDATE bolt_discussion_comment SET updated_at = '2020-01-01 10:00:00'");
        $app->em->clear();
        $root = $app->em->find(DiscussionComment::class, 1);
        self::assertNotNull($root);
        $manager->setStatus($root, CommentStatus::Published);
        self::assertSame(3, $extension->count('demo'));
        self::assertCount(3, $this->comments($this->get($app, '/x?changes=' . $cursor)));
    }

    public function testModerationNeedsTheSameQueriesForAnyNumberOfReplies(): void
    {
        $count = [];
        foreach ([1, 50] as $replies) {
            $app = new TestApp(self::UNSIGNED, databaseUrl: TestApp::databaseUrl());
            $this->popularComments($app, 1, $replies);
            $manager = $app->get(DiscussionManager::class);
            $root = $app->em->find(DiscussionComment::class, 1);
            self::assertNotNull($root);

            $count[$replies] = [
                'spam' => count($app->queries->during(static fn () => $manager->setStatus($root, CommentStatus::Spam))),
                'delete' => count($app->queries->during(static fn () => $manager->deleteComment($root))),
            ];
            self::assertSame([], $app->em->getConnection()->fetchFirstColumn('SELECT id FROM bolt_discussion_comment'));
            self::assertSame([], $app->em->getConnection()->fetchFirstColumn('SELECT id FROM bolt_discussion_reaction'));
        }

        self::assertSame($count[1], $count[50]);
    }

    public function testDeletingAReplyKeepsTheRestOfTheThread(): void
    {
        $app = new TestApp(self::UNSIGNED);
        $this->popularComments($app, 2, 2);
        $reply = $app->em->find(DiscussionComment::class, 2);
        self::assertNotNull($reply);

        $app->get(DiscussionManager::class)->deleteComment($reply);

        self::assertEquals([1, 3, 4, 5, 6], $app->em->getConnection()->fetchFirstColumn('SELECT id FROM bolt_discussion_comment ORDER BY id'));
        self::assertEquals([1, 3, 4, 5, 6], $app->em->getConnection()->fetchFirstColumn('SELECT comment_id FROM bolt_discussion_reaction ORDER BY comment_id'));
    }

    public function testOnlyConfiguredReactionsAreListedInTheConfiguredOrder(): void
    {
        $app = new TestApp(self::UNSIGNED + ['reactions' => ['🎉', '👍']]);
        $comment = $app->comment('Hello');
        foreach (['👍', '😂', '🎉'] as $emoji) {
            $app->save((new DiscussionReaction())->setComment($comment)->setEmoji($emoji)->setVisitorToken('anon:x'));
        }

        $reactions = $this->comments($this->get($app, '/x'))[(int) $comment->getId()]['reactions'] ?? null;
        self::assertIsArray($reactions);
        self::assertSame(['🎉', '👍'], array_column($reactions, 'emoji'));
    }

    public function testErrorsUseTheLanguageOfThePage(): void
    {
        $app = new TestApp(self::UNSIGNED);
        $error = static function (string $locale) use ($app): string {
            $response = $app->api()->create('demo', $app->post('/x', ['body' => ''], headers: ['X-BD-Locale' => $locale]));
            $data = json_decode((string) $response->getContent(), true);

            return is_array($data) && is_string($data['error'] ?? null) ? $data['error'] : '';
        };

        self::assertSame($app->translator->trans('Comment cannot be empty.', [], 'bolt_discussion', 'cs'), $error('cs'));
        self::assertNotSame('Comment cannot be empty.', $error('cs'));
        self::assertSame('Comment cannot be empty.', $error('de'), 'German is not a language of this site.');
        self::assertSame('Comment cannot be empty.', $error('../x'));
    }

    /**
     * Root comments with replies ("Reply 1", "Reply 2", …) and one reaction to each comment.
     */
    private function popularComments(TestApp $app, int $roots, int $replies): void
    {
        for ($i = 0; $i < $roots; ++$i) {
            $root = $app->comment('Popular');
            $thread = [$root];
            for ($j = 1; $j <= $replies; ++$j) {
                $thread[] = $app->comment('Reply ' . $j, parent: $root);
            }
            $app->save(...array_map(
                static fn (DiscussionComment $comment): DiscussionReaction => (new DiscussionReaction())->setComment($comment)->setEmoji('👍')->setVisitorToken('anon:x'),
                $thread
            ));
        }
        $app->em->clear();
    }

    /**
     * @return array<mixed>
     */
    private function get(TestApp $app, string $url): array
    {
        $response = $app->api()->list('demo', $app->enter(Request::create($url)));
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        $data = json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($data);

        return $data;
    }

    /**
     * @param array<mixed> $data
     * @return array<int, array<mixed>> by id
     */
    private function comments(array $data): array
    {
        self::assertIsArray($data['comments'] ?? null);
        $comments = [];
        foreach ($data['comments'] as $comment) {
            self::assertIsArray($comment);
            self::assertIsInt($comment['id']);
            $comments[$comment['id']] = $comment;
        }

        return $comments;
    }

    /**
     * @param array<mixed> $data
     * @return list<int> the ids of the replies to $parentId
     */
    private function ids(array $data, int $parentId): array
    {
        return array_keys(array_filter($this->comments($data), static fn (array $comment): bool => $comment['parentId'] === $parentId));
    }

    /**
     * What the widget asks for next. Versions before 2.2 only knew the highest id.
     *
     * @param array<mixed> $data
     */
    private function nextPoll(array $data): string
    {
        return isset($data['cursor']) ? 'changes=' . $this->cursor($data) : http_build_query(['since' => $data['lastId'] ?? 0]);
    }

    /**
     * @param array<mixed> $data
     */
    private function cursor(array $data): string
    {
        self::assertIsString($data['cursor'] ?? null, 'The answer has a cursor for the next poll.');

        return $data['cursor'];
    }
}
