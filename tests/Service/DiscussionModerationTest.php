<?php

declare(strict_types=1);

namespace Bolt\Discussion\Tests\Service;

use Bolt\Discussion\Entity\DiscussionComment;
use Bolt\Discussion\Enum\CommentStatus;
use Bolt\Discussion\Repository\DiscussionCommentRepository;
use Bolt\Discussion\Repository\DiscussionReactionRepository;
use Bolt\Discussion\Service\DiscussionConfig;
use Bolt\Discussion\Service\DiscussionManager;
use Bolt\Discussion\Service\SpamChecker;
use Bolt\Discussion\Service\VisitorTokenProvider;
use Bolt\Utils\ThumbnailHelper;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Symfony\Component\Security\Core\Role\RoleHierarchy;

/**
 * Admin-facing moderation actions used by the backend controller and the
 * frontend delete button.
 */
class DiscussionModerationTest extends TestCase
{
    private function manager(
        EntityManagerInterface $em,
        ?DiscussionCommentRepository $comments = null,
        ?DiscussionReactionRepository $reactions = null,
    ): DiscussionManager {
        return new DiscussionManager(
            $em,
            $comments ?? self::createStub(DiscussionCommentRepository::class),
            $reactions ?? self::createStub(DiscussionReactionRepository::class),
            self::createStub(DiscussionConfig::class),
            self::createStub(SpamChecker::class),
            self::createStub(VisitorTokenProvider::class),
            self::createStub(ThumbnailHelper::class),
            'test-ip-hash-key',
            new RoleHierarchy([]),
        );
    }

    /**
     * Runs transactions like the real one, which also flushes at their end.
     */
    private function entityManager(): EntityManagerInterface&MockObject
    {
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::once())->method('wrapInTransaction')->willReturnCallback(static fn (callable $work): mixed => $work($em));

        return $em;
    }

    private function comment(int $id, ?DiscussionComment $parent = null): DiscussionComment
    {
        $comment = (new DiscussionComment())->setReference('demo')->setStatus(CommentStatus::Published);
        if ($parent !== null) {
            $comment->setParent($parent);
        }
        (new ReflectionProperty(DiscussionComment::class, 'id'))->setValue($comment, $id);

        return $comment;
    }

    public function testDeleteRemovesTheComment(): void
    {
        $comment = $this->comment(1);
        $em = $this->entityManager();
        $em->expects(self::once())->method('remove')->with($comment);

        $this->manager($em)->deleteComment($comment);
    }

    public function testDeletingRootRemovesItsReactionsAndRepliesFirst(): void
    {
        $root = $this->comment(1);
        $removed = [];

        $reactions = $this->createMock(DiscussionReactionRepository::class);
        $reactions->expects(self::once())->method('deleteForThread')->with($root)->willReturnCallback(static function () use (&$removed): void {
            $removed[] = 'reactions';
        });
        $comments = $this->createMock(DiscussionCommentRepository::class);
        $comments->expects(self::once())->method('deleteReplies')->with($root)->willReturnCallback(static function () use (&$removed): void {
            $removed[] = 'replies';
        });
        $em = $this->entityManager();
        $em->expects(self::once())->method('remove')->with($root)->willReturnCallback(static function () use (&$removed): void {
            $removed[] = 'root';
        });

        $this->manager($em, $comments, $reactions)->deleteComment($root);

        self::assertSame(['reactions', 'replies', 'root'], $removed);
    }

    public function testDeletingReplyLeavesItsParentAlone(): void
    {
        $root = $this->comment(1);
        $reply = $this->comment(2, $root);

        $comments = $this->createMock(DiscussionCommentRepository::class);
        $comments->expects(self::never())->method('deleteReplies');

        $reactions = $this->createMock(DiscussionReactionRepository::class);
        $reactions->expects(self::once())->method('deleteForThread')->with($reply);

        $em = $this->entityManager();
        $em->expects(self::once())->method('remove')->with($reply);

        $this->manager($em, $comments, $reactions)->deleteComment($reply);
    }

    public function testApprovePendingComment(): void
    {
        $comment = (new DiscussionComment())->setReference('demo')->setStatus(CommentStatus::Pending);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::once())->method('flush');

        $this->manager($em)->setStatus($comment, CommentStatus::Published);

        self::assertSame(CommentStatus::Published, $comment->getStatus());
    }

    public function testMarkAsSpam(): void
    {
        $comment = (new DiscussionComment())->setReference('demo')->setStatus(CommentStatus::Published);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::once())->method('flush');

        $this->manager($em)->setStatus($comment, CommentStatus::Spam);

        self::assertSame(CommentStatus::Spam, $comment->getStatus());
    }
}
