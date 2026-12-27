<?php

declare(strict_types=1);

namespace Bolt\Discussion\Tests\Integration;

use Bolt\Discussion\Controller\Backend\DiscussionAdminController;
use Bolt\Discussion\Entity\DiscussionComment;
use Bolt\Discussion\Entity\DiscussionReaction;
use Bolt\Discussion\Enum\CommentStatus;
use Bolt\Discussion\Tests\Support\RecordingCsrfTokenManager;
use Bolt\Discussion\Tests\Support\TestApp;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The moderation screens, rendered with the shipped templates.
 */
class ModerationScreensTest extends TestCase
{
    /**
     * @return iterable<string, array{CommentStatus, bool, bool}>
     */
    public static function buttons(): iterable
    {
        yield 'published' => [CommentStatus::Published, false, true];
        yield 'pending' => [CommentStatus::Pending, true, true];
        yield 'spam' => [CommentStatus::Spam, true, false];
    }

    #[DataProvider('buttons')]
    public function testEveryStatusCanBeChanged(CommentStatus $status, bool $canApprove, bool $canMarkSpam): void
    {
        $app = new TestApp();
        $id = $app->comment('Hello', status: $status)->getId();

        $html = $this->thread($app);

        self::assertSame($canApprove, str_contains($html, sprintf('/extension/discussion/comment/%d/restore', $id)));
        self::assertSame($canMarkSpam, str_contains($html, sprintf('/extension/discussion/comment/%d/spam', $id)));
        self::assertSame($status === CommentStatus::Spam, str_contains($html, 'Not spam'));
        self::assertStringContainsString(sprintf('/extension/discussion/comment/%d/delete', $id), $html);
    }

    public function testThreadShowsRepliesBelowTheirCommentWithReactions(): void
    {
        $app = new TestApp();
        $app->translator->setLocale('cs');
        $root = $app->comment('Root');
        $app->comment('Reply older', parent: $root);
        $app->comment('Reply newer', parent: $root);
        // Versions before 2.2 kept deleted comments, and a reply could outlive its root.
        $deleted = $app->comment('Deleted parent', status: CommentStatus::Deleted);
        $app->comment('Orphan reply', parent: $deleted);
        $app->save((new DiscussionReaction())->setComment($root)->setEmoji('👍')->setVisitorToken('anon:x'));
        $app->em->getConnection()->executeStatement("UPDATE bolt_discussion_comment SET created_at = datetime('2026-01-01', '+' || id || ' minutes')");
        $app->em->clear();

        $html = $this->thread($app);

        // Czech has its own form for 2 to 4.
        self::assertStringContainsString('4 komentáře', $html);
        self::assertStringContainsString('2 odpovědi', $html);
        self::assertStringNotContainsString('Deleted parent', $html);
        self::assertMatchesRegularExpression('~<span aria-hidden="true">👍</span> 1~', $html);
        $order = array_map(static fn (string $text): int|false => mb_strpos($html, $text), ['Root', 'Reply older', 'Reply newer', 'Orphan reply']);
        $sorted = $order;
        sort($sorted);
        self::assertSame($sorted, $order);
    }

    public function testOverviewShowsHowManyCommentsWait(): void
    {
        $app = new TestApp();
        self::assertStringContainsString('No comments have been posted yet.', $this->index($app));

        $app->comment('Hello');
        $app->comment('Waiting', status: CommentStatus::Pending);
        $html = $this->index($app);
        self::assertStringContainsString('<code>demo</code>', $html);
        self::assertStringContainsString('<span class="bd-badge bd-badge--warning">1</span>', $html);
    }

    public function testOverviewIsPaged(): void
    {
        $app = new TestApp();
        for ($i = 1; $i <= 60; ++$i) {
            $app->comment('Hello', sprintf('page-%02d', $i));
        }
        $app->em->getConnection()->executeStatement("UPDATE bolt_discussion_comment SET created_at = datetime('2026-01-01', '+' || id || ' minutes')");

        $first = $this->index($app);
        self::assertSame(50, mb_substr_count($first, 'View'));
        self::assertStringContainsString('page-60', $first);
        self::assertStringNotContainsString('page-10', $first);
        self::assertStringContainsString('[page 1 of 2]', $first);

        $second = $this->index($app, '?page=2');
        self::assertSame(10, mb_substr_count($second, 'View'));
        self::assertStringContainsString('page-10', $second);
        self::assertStringContainsString('page-01', $this->index($app, '?page=99'), 'A page beyond the end shows the last one.');
        self::assertStringContainsString('page-60', $this->index($app, '?page=x'));
    }

    public function testThreadIsPagedByRootComment(): void
    {
        $app = new TestApp();
        for ($i = 1; $i <= 30; ++$i) {
            $root = $app->comment('Root ' . $i . '.');
            $app->comment('Reply to ' . $i . '.', parent: $root);
        }
        $app->em->clear();

        $first = $this->thread($app);
        self::assertStringContainsString('60 comments', $first);
        self::assertStringContainsString('Root 30.', $first);
        self::assertStringContainsString('Reply to 30.', $first);
        self::assertStringNotContainsString('Root 5.', $first);
        self::assertStringNotContainsString('Reply to 5.', $first);
        self::assertStringContainsString('[page 1 of 2]', $first);

        $second = $this->thread($app, '?page=2');
        self::assertStringContainsString('Root 5.', $second);
        self::assertStringContainsString('Reply to 5.', $second);
        self::assertStringNotContainsString('Root 30.', $second);
    }

    public function testThreadShowsOnlyTheLatestRepliesOfAComment(): void
    {
        $app = new TestApp();
        $quiet = $app->comment('Quiet root');
        $app->comment('Only reply', parent: $quiet);
        $popular = $app->comment('Popular root');
        for ($i = 1; $i <= 45; ++$i) {
            $app->comment('Reply ' . $i . '.', parent: $popular, status: $i % 2 === 0 ? CommentStatus::Spam : CommentStatus::Published);
        }
        $app->em->getConnection()->executeStatement("UPDATE bolt_discussion_comment SET created_at = datetime('2026-01-01', '+' || id || ' minutes')");
        $app->em->clear();

        $html = $this->thread($app);

        self::assertSame(20, preg_match_all('/Reply \d+\./', $html));
        self::assertStringContainsString('Reply 45.', $html);
        self::assertStringNotContainsString('Reply 25.', $html);
        self::assertLessThan(mb_strpos($html, 'Reply 45.'), mb_strpos($html, 'Reply 26.'), 'In the order of the discussion.');
        self::assertStringContainsString('45 replies', $html);
        self::assertStringContainsString('Only reply', $html);
        self::assertStringContainsString(sprintf('/extension/discussion/comment/%d/replies"', $popular->getId()), $html);
        self::assertStringNotContainsString(sprintf('/extension/discussion/comment/%d/replies"', $quiet->getId()), $html);
    }

    public function testAllRepliesOfACommentArePaged(): void
    {
        $app = new TestApp();
        $root = $app->comment('Popular root');
        $replies = [];
        for ($i = 1; $i <= 60; ++$i) {
            $replies[$i] = $app->comment('Reply ' . $i . '.', parent: $root);
        }
        $controller = $app->get(DiscussionAdminController::class);
        $page = static fn (string $query): string => (string) $controller->replies($root, $app->enter(Request::create('/x' . $query)))->getContent();

        $first = $page('');
        self::assertStringContainsString('Popular root', $first);
        self::assertStringContainsString('60 replies', $first);
        self::assertSame(50, preg_match_all('/Reply \d+\./', $first));
        self::assertStringContainsString('Reply 60.', $first);
        self::assertStringNotContainsString('Reply 10.', $first);
        self::assertStringContainsString('[page 1 of 2]', $first);
        self::assertStringContainsString('Reply 10.', $page('?page=2'));

        // Moderating a reply there leads back there; the root is gone after its deletion.
        $act = static fn (DiscussionComment $comment, string $action): string => $controller->action($comment, $action, $app->enter(Request::create('/x', 'POST', [
            '_token' => RecordingCsrfTokenManager::TOKEN,
            'return' => 'replies',
        ])))->getTargetUrl();
        self::assertSame(sprintf('/extension/discussion/comment/%d/replies', $root->getId()), $act($replies[3], 'spam'));
        self::assertSame('/extension/discussion/view/demo', $act($root, 'delete'));
    }

    public function testRepliesOfADeletedCommentHaveNoPage(): void
    {
        $app = new TestApp();
        $deleted = $app->comment('Deleted by an older version', status: CommentStatus::Deleted);

        $this->expectException(NotFoundHttpException::class);
        $app->get(DiscussionAdminController::class)->replies($deleted, $app->enter(Request::create('/x')));
    }

    public function testPendingCommentsOfAllDiscussionsAreInOnePlace(): void
    {
        $app = new TestApp();
        $app->comment('Published one', 'a');
        $older = $app->comment('Waiting in a', 'a', status: CommentStatus::Pending);
        $app->comment('Waiting in b', 'b', status: CommentStatus::Pending);

        self::assertStringContainsString('/extension/discussion/pending', $this->index($app));

        $app->enter(Request::create('/bolt/extension/discussion/pending'));
        $html = (string) $app->get(DiscussionAdminController::class)->pending(Request::create('/bolt/extension/discussion/pending'))->getContent();
        self::assertStringNotContainsString('Published one', $html);
        self::assertLessThan(mb_strpos($html, 'Waiting in b'), mb_strpos($html, 'Waiting in a'), 'The oldest comes first.');

        // Approving there leads back there, not to the thread.
        $request = $app->enter(Request::create('/x', 'POST', [
            '_token' => RecordingCsrfTokenManager::TOKEN,
            'return' => 'pending',
        ]));
        $response = $app->get(DiscussionAdminController::class)->action($older, 'restore', $request);
        self::assertSame('/extension/discussion/pending', $response->getTargetUrl());
        self::assertSame(CommentStatus::Published, $older->getStatus());
    }

    private function index(TestApp $app, string $query = ''): string
    {
        $request = $app->enter(Request::create('/bolt/extension/discussion' . $query));

        return (string) $app->get(DiscussionAdminController::class)->index($request)->getContent();
    }

    private function thread(TestApp $app, string $query = ''): string
    {
        $request = $app->enter(Request::create('/bolt/extension/discussion/view/demo' . $query));

        return (string) $app->get(DiscussionAdminController::class)->thread('demo', $request)->getContent();
    }
}
