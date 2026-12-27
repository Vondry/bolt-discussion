<?php

declare(strict_types=1);

namespace Bolt\Discussion\Tests\Service;

use Bolt\Discussion\Entity\DiscussionComment;
use Bolt\Discussion\Entity\DiscussionReaction;
use Bolt\Discussion\Enum\CommentStatus;
use Bolt\Discussion\Exception\RateLimitException;
use Bolt\Discussion\Exception\ValidationException;
use Bolt\Discussion\Repository\DiscussionCommentRepository;
use Bolt\Discussion\Repository\DiscussionReactionRepository;
use Bolt\Discussion\Service\DiscussionConfig;
use Bolt\Discussion\Service\DiscussionManager;
use Bolt\Discussion\Service\SpamChecker;
use Bolt\Discussion\Service\VisitorTokenProvider;
use Bolt\Entity\User;
use Bolt\Utils\ThumbnailHelper;
use Doctrine\DBAL\Driver\Exception;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Role\RoleHierarchy;

/**
 * Covers the core user-facing rules: validation, one-level threading,
 * moderation/spam decisions, and reaction toggling.
 */
class DiscussionManagerTest extends TestCase
{
    private EntityManagerInterface&Stub $em;
    private DiscussionCommentRepository&Stub $comments;
    private DiscussionReactionRepository&Stub $reactions;
    private DiscussionConfig&Stub $config;
    private SpamChecker&Stub $spamChecker;
    private VisitorTokenProvider&Stub $visitor;
    private ThumbnailHelper&Stub $thumbnails;

    protected function setUp(): void
    {
        $this->em = self::createStub(EntityManagerInterface::class);
        $this->comments = self::createStub(DiscussionCommentRepository::class);
        $this->reactions = self::createStub(DiscussionReactionRepository::class);
        $this->config = self::createStub(DiscussionConfig::class);
        $this->spamChecker = self::createStub(SpamChecker::class);
        $this->visitor = self::createStub(VisitorTokenProvider::class);
        $this->thumbnails = self::createStub(ThumbnailHelper::class);

        // Sensible defaults; individual tests override as needed.
        $this->config->method('maxLength')->willReturn(2000);
        $this->config->method('requireName')->willReturn(true);
        $this->config->method('repliesEnabled')->willReturn(true);
        $this->config->method('isQueueModeration')->willReturn(false);
        $this->config->method('reactionsEnabled')->willReturn(true);
        $this->config->method('isAllowedReaction')->willReturnCallback(
            static fn (string $e): bool => in_array($e, ['👍', '❤️'], true)
        );
        $this->config->method('reactions')->willReturn(['👍', '❤️']);
        $this->config->method('pageSize')->willReturn(10);
        $this->config->method('clampPageSize')->willReturnCallback(
            static fn (int $n): int => $n < 1 ? 10 : min($n, 100)
        );
    }

    private function manager(): DiscussionManager
    {
        return new DiscussionManager(
            $this->em,
            $this->comments,
            $this->reactions,
            $this->config,
            $this->spamChecker,
            $this->visitor,
            $this->thumbnails,
            'test-ip-hash-key',
            new RoleHierarchy([]),
        );
    }

    private function request(string $ip = '203.0.113.5'): Request
    {
        return Request::create('/discussion/api/demo', 'POST', server: ['REMOTE_ADDR' => $ip]);
    }

    public function testEmptyBodyIsRejected(): void
    {
        $this->visitor->method('getUser')->willReturn(null);

        $this->expectException(ValidationException::class);
        $this->manager()->createComment('demo', ['body' => '   ', 'authorName' => 'Jo'], $this->request());
    }

    public function testTooLongBodyIsRejected(): void
    {
        $this->visitor->method('getUser')->willReturn(null);
        $this->config = self::createStub(DiscussionConfig::class);

        $manager = new DiscussionManager($this->em, $this->comments, $this->reactions, $this->config, $this->spamChecker, $this->visitor, $this->thumbnails, 'test-ip-hash-key', new RoleHierarchy([]));
        $this->config->method('maxLength')->willReturn(5);

        $this->expectException(ValidationException::class);
        $manager->createComment('demo', ['body' => 'way too long', 'authorName' => 'Jo'], $this->request());
    }

    public function testAnonymousMissingNameIsRejectedWhenRequired(): void
    {
        $this->visitor->method('getUser')->willReturn(null);

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('name');
        $this->manager()->createComment('demo', ['body' => 'Hello', 'authorName' => ''], $this->request());
    }

    public function testInvalidReferenceIsRejectedBeforePersistence(): void
    {
        $em = $this->createMock(EntityManagerInterface::class);
        $this->em = $em;
        $em->expects(self::never())->method('persist');

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('reference');
        $this->manager()->createComment(str_repeat('a', 192), ['body' => 'Hello', 'authorName' => 'Jo'], $this->request());
    }

    public function testMalformedHoneypotFieldIsRejectedBeforePersistence(): void
    {
        $em = $this->createMock(EntityManagerInterface::class);
        $this->em = $em;
        $this->visitor->method('getUser')->willReturn(null);
        $em->expects(self::never())->method('persist');

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('Invalid comment request.');
        $this->manager()->createComment('demo', [
            'body' => 'Hello',
            'authorName' => 'Jo',
            'website' => ['https://spam.example'],
        ], $this->request());
    }

    public function testMalformedParentIdIsRejectedBeforePersistence(): void
    {
        $em = $this->createMock(EntityManagerInterface::class);
        $this->em = $em;
        $comments = $this->createMock(DiscussionCommentRepository::class);
        $this->comments = $comments;
        $this->visitor->method('getUser')->willReturn(null);
        $this->spamChecker->method('isHoneypotTripped')->willReturn(false);
        $comments->expects(self::never())->method('find');
        $em->expects(self::never())->method('persist');

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('Invalid comment request.');
        $this->manager()->createComment('demo', [
            'body' => 'Hello',
            'authorName' => 'Jo',
            'parentId' => ['1'],
        ], $this->request());
    }

    public function testNonNumericParentIdIsRejectedBeforeLookup(): void
    {
        $em = $this->createMock(EntityManagerInterface::class);
        $this->em = $em;
        $comments = $this->createMock(DiscussionCommentRepository::class);
        $this->comments = $comments;
        $this->visitor->method('getUser')->willReturn(null);
        $this->spamChecker->method('isHoneypotTripped')->willReturn(false);
        $comments->expects(self::never())->method('find');
        $em->expects(self::never())->method('persist');

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('replying to no longer exists');
        $this->manager()->createComment('demo', [
            'body' => 'Hello',
            'authorName' => 'Jo',
            'parentId' => 'abc',
        ], $this->request());
    }

    public function testAnonymousAutoModerationPublishesImmediately(): void
    {
        $em = $this->createMock(EntityManagerInterface::class);
        $this->em = $em;
        $this->visitor->method('getUser')->willReturn(null);
        $this->spamChecker->method('isHoneypotTripped')->willReturn(false);
        $this->spamChecker->method('matchesSpamRegex')->willReturn(false);
        $this->spamChecker->method('commentRetryAfter')->willReturn(null);
        $em->expects(self::once())->method('persist')->with(
            self::isInstanceOf(DiscussionComment::class)
        );
        $em->expects(self::once())->method('flush');

        $result = $this->manager()->createComment('demo', ['body' => 'Hello', 'authorName' => 'Jo'], $this->request());

        self::assertSame('published', $result['status']);
        self::assertNotNull($result['comment']);
        self::assertSame('Jo', $result['comment']['author']);
    }

    public function testAnonymousWithoutRequiredNameUsesFallbackName(): void
    {
        $config = self::createStub(DiscussionConfig::class);
        $config->method('maxLength')->willReturn(2000);
        $config->method('requireName')->willReturn(false);
        $config->method('isQueueModeration')->willReturn(false);
        $manager = new DiscussionManager($this->em, $this->comments, $this->reactions, $config, $this->spamChecker, $this->visitor, $this->thumbnails, 'test-ip-hash-key', new RoleHierarchy([]));

        $this->visitor->method('getUser')->willReturn(null);
        $this->spamChecker->method('isHoneypotTripped')->willReturn(false);
        $this->spamChecker->method('matchesSpamRegex')->willReturn(false);
        $this->spamChecker->method('commentRetryAfter')->willReturn(null);

        $result = $manager->createComment('demo', ['body' => 'Hello', 'authorName' => ''], $this->request());

        self::assertNotNull($result['comment']);
        self::assertSame('Anonymous', $result['comment']['author']);
    }

    public function testCreateCommentAcceptsBooleanScalarInputAndMissingClientIp(): void
    {
        $spamChecker = $this->createMock(SpamChecker::class);
        $this->spamChecker = $spamChecker;
        $em = $this->createMock(EntityManagerInterface::class);
        $this->em = $em;
        $this->visitor->method('getUser')->willReturn(null);
        $spamChecker->method('isHoneypotTripped')->willReturn(false);
        $spamChecker->method('matchesSpamRegex')->willReturn(false);
        $spamChecker->expects(self::atLeastOnce())->method('commentRetryAfter')->with(null)->willReturn(null);
        $em->expects(self::once())->method('persist')->with(
            self::callback(static fn (DiscussionComment $comment): bool => $comment->getBody() === '1')
        );

        $request = Request::create('/discussion/api/demo', 'POST', server: []);
        $request->server->remove('REMOTE_ADDR');
        $result = $this->manager()->createComment('demo', ['body' => true, 'authorName' => 'Jo'], $request);

        self::assertSame('published', $result['status']);
    }

    public function testAnonymousQueueModerationProducesPending(): void
    {
        $config = self::createStub(DiscussionConfig::class);
        $config->method('maxLength')->willReturn(2000);
        $config->method('requireName')->willReturn(true);
        $config->method('isQueueModeration')->willReturn(true);
        $manager = new DiscussionManager($this->em, $this->comments, $this->reactions, $config, $this->spamChecker, $this->visitor, $this->thumbnails, 'test-ip-hash-key', new RoleHierarchy([]));

        $this->visitor->method('getUser')->willReturn(null);
        $this->spamChecker->method('isHoneypotTripped')->willReturn(false);
        $this->spamChecker->method('matchesSpamRegex')->willReturn(false);
        $this->spamChecker->method('commentRetryAfter')->willReturn(null);

        $result = $manager->createComment('demo', ['body' => 'Hello', 'authorName' => 'Jo'], $this->request());

        self::assertSame('pending', $result['status']);
    }

    public function testLoggedInUserAlwaysPublishesEvenInQueueMode(): void
    {
        $config = self::createStub(DiscussionConfig::class);
        $config->method('maxLength')->willReturn(2000);
        $config->method('isQueueModeration')->willReturn(true);
        $manager = new DiscussionManager($this->em, $this->comments, $this->reactions, $config, $this->spamChecker, $this->visitor, $this->thumbnails, 'test-ip-hash-key', new RoleHierarchy([]));

        $user = self::createStub(User::class);
        $user->method('getId')->willReturn(7);
        $user->method('getDisplayName')->willReturn('Admin');
        $this->comments->method('findAuthors')->willReturn([
            7 => ['username' => 'admin', 'avatar' => '', 'roles' => ['ROLE_EDITOR']],
        ]);
        $this->visitor->method('getUser')->willReturn($user);
        $this->spamChecker->method('isHoneypotTripped')->willReturn(false);
        $this->spamChecker->method('matchesSpamRegex')->willReturn(false);

        $result = $manager->createComment('demo', ['body' => 'Hi', 'authorName' => ''], $this->request());

        self::assertSame('published', $result['status']);
        self::assertNotNull($result['comment']);
        self::assertTrue($result['comment']['authenticated']);
        self::assertSame('Admin', $result['comment']['author']);
    }

    public function testHoneypotIsDroppedWithoutPersisting(): void
    {
        $em = $this->createMock(EntityManagerInterface::class);
        $this->em = $em;
        $this->visitor->method('getUser')->willReturn(null);
        $this->spamChecker->method('isHoneypotTripped')->willReturn(true);
        // Honeypot trips must never reach the database (anti-flooding).
        $em->expects(self::never())->method('persist');
        $em->expects(self::never())->method('flush');

        $result = $this->manager()->createComment('demo', ['body' => 'buy now', 'authorName' => 'Bot', 'website' => 'http://x'], $this->request());

        // Looks like a success to the bot, but nothing was stored or returned.
        self::assertSame('published', $result['status']);
        self::assertNull($result['comment']);
    }

    public function testRegexSpamIsStoredButNeverReturned(): void
    {
        $em = $this->createMock(EntityManagerInterface::class);
        $this->em = $em;
        $this->visitor->method('getUser')->willReturn(null);
        $this->spamChecker->method('isHoneypotTripped')->willReturn(false);
        $this->spamChecker->method('commentRetryAfter')->willReturn(null);
        $this->spamChecker->method('matchesSpamRegex')->willReturn(true);
        $em->expects(self::once())->method('persist');

        $result = $this->manager()->createComment('demo', ['body' => 'spammy', 'authorName' => 'Bot'], $this->request());

        self::assertSame('spam', $result['status']);
        self::assertNull($result['comment'], 'Spam must not be echoed back to the client.');
    }

    public function testRegexSpamIsAlsoRateLimited(): void
    {
        $em = $this->createMock(EntityManagerInterface::class);
        $this->em = $em;
        $this->visitor->method('getUser')->willReturn(null);
        $this->spamChecker->method('isHoneypotTripped')->willReturn(false);
        $this->spamChecker->method('matchesSpamRegex')->willReturn(true);
        $this->spamChecker->method('commentRetryAfter')->willReturn(7);
        $em->expects(self::never())->method('persist');

        $this->expectException(ValidationException::class);
        $this->manager()->createComment('demo', ['body' => 'spammy', 'authorName' => 'Bot'], $this->request());
    }

    public function testRateLimitedAnonymousIsRejected(): void
    {
        $em = $this->createMock(EntityManagerInterface::class);
        $this->em = $em;
        $this->visitor->method('getUser')->willReturn(null);
        $this->spamChecker->method('isHoneypotTripped')->willReturn(false);
        $this->spamChecker->method('matchesSpamRegex')->willReturn(false);
        $this->spamChecker->method('commentRetryAfter')->willReturn(7);
        $em->expects(self::never())->method('persist');

        $this->expectException(ValidationException::class);
        $this->manager()->createComment('demo', ['body' => 'Hello', 'authorName' => 'Jo'], $this->request());
    }

    public function testReplyToRootIsAccepted(): void
    {
        $comments = $this->createMock(DiscussionCommentRepository::class);
        $this->comments = $comments;
        $root = (new DiscussionComment())->setReference('demo')->setStatus(CommentStatus::Published);
        $comments->expects(self::atLeastOnce())->method('find')->with(1)->willReturn($root);
        $this->visitor->method('getUser')->willReturn(null);
        $this->spamChecker->method('isHoneypotTripped')->willReturn(false);
        $this->spamChecker->method('matchesSpamRegex')->willReturn(false);
        $this->spamChecker->method('commentRetryAfter')->willReturn(null);

        $result = $this->manager()->createComment('demo', ['body' => 'A reply', 'authorName' => 'Jo', 'parentId' => 1], $this->request());

        self::assertSame('published', $result['status']);
    }

    public function testReplyWithBlankParentIdIsTreatedAsRootComment(): void
    {
        $comments = $this->createMock(DiscussionCommentRepository::class);
        $this->comments = $comments;
        $comments->expects(self::never())->method('find');
        $this->visitor->method('getUser')->willReturn(null);
        $this->spamChecker->method('isHoneypotTripped')->willReturn(false);
        $this->spamChecker->method('matchesSpamRegex')->willReturn(false);
        $this->spamChecker->method('commentRetryAfter')->willReturn(null);

        $result = $this->manager()->createComment('demo', ['body' => 'A root', 'authorName' => 'Jo', 'parentId' => ' 0 '], $this->request());

        self::assertSame('published', $result['status']);
    }

    public function testNegativeParentIdIsTreatedAsRootComment(): void
    {
        $comments = $this->createMock(DiscussionCommentRepository::class);
        $this->comments = $comments;
        $comments->expects(self::never())->method('find');
        $this->visitor->method('getUser')->willReturn(null);
        $this->spamChecker->method('isHoneypotTripped')->willReturn(false);
        $this->spamChecker->method('matchesSpamRegex')->willReturn(false);
        $this->spamChecker->method('commentRetryAfter')->willReturn(null);

        $result = $this->manager()->createComment('demo', ['body' => 'A root', 'authorName' => 'Jo', 'parentId' => -1], $this->request());

        self::assertSame('published', $result['status']);
    }

    public function testReplyIsRejectedWhenRepliesAreDisabled(): void
    {
        $comments = $this->createMock(DiscussionCommentRepository::class);
        $this->comments = $comments;
        $root = (new DiscussionComment())->setReference('demo')->setStatus(CommentStatus::Published);
        $this->visitor->method('getUser')->willReturn(null);
        $this->spamChecker->method('isHoneypotTripped')->willReturn(false);

        $config = self::createStub(DiscussionConfig::class);
        $config->method('maxLength')->willReturn(2000);
        $config->method('requireName')->willReturn(true);
        $config->method('repliesEnabled')->willReturn(false);
        $manager = new DiscussionManager($this->em, $this->comments, $this->reactions, $config, $this->spamChecker, $this->visitor, $this->thumbnails, 'test-ip-hash-key', new RoleHierarchy([]));

        $comments->expects(self::never())->method('find')->with($root);

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('Replies are disabled.');
        $manager->createComment('demo', ['body' => 'A reply', 'authorName' => 'Jo', 'parentId' => 1], $this->request());
    }

    public function testReplyToPendingCommentIsRejected(): void
    {
        $comments = $this->createMock(DiscussionCommentRepository::class);
        $this->comments = $comments;
        $root = (new DiscussionComment())->setReference('demo')->setStatus(CommentStatus::Pending);
        $comments->expects(self::atLeastOnce())->method('find')->with(1)->willReturn($root);
        $this->visitor->method('getUser')->willReturn(null);
        $this->spamChecker->method('isHoneypotTripped')->willReturn(false);

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('You cannot reply');
        $this->manager()->createComment('demo', ['body' => 'A reply', 'authorName' => 'Jo', 'parentId' => 1], $this->request());
    }

    public function testNestedReplyIsRejected(): void
    {
        $comments = $this->createMock(DiscussionCommentRepository::class);
        $this->comments = $comments;
        $root = (new DiscussionComment())->setReference('demo')->setStatus(CommentStatus::Published);
        $reply = (new DiscussionComment())->setReference('demo')->setStatus(CommentStatus::Published)->setParent($root);
        $comments->expects(self::atLeastOnce())->method('find')->with(2)->willReturn($reply);
        $this->visitor->method('getUser')->willReturn(null);

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('nested');
        $this->manager()->createComment('demo', ['body' => 'nope', 'authorName' => 'Jo', 'parentId' => 2], $this->request());
    }

    public function testReplyToCommentFromOtherReferenceIsRejected(): void
    {
        $comments = $this->createMock(DiscussionCommentRepository::class);
        $this->comments = $comments;
        $root = (new DiscussionComment())->setReference('other')->setStatus(CommentStatus::Published);
        $comments->expects(self::atLeastOnce())->method('find')->with(1)->willReturn($root);
        $this->visitor->method('getUser')->willReturn(null);

        $this->expectException(ValidationException::class);
        $this->manager()->createComment('demo', ['body' => 'x', 'authorName' => 'Jo', 'parentId' => 1], $this->request());
    }

    public function testToggleReactionAddsWhenAbsent(): void
    {
        $em = $this->createMock(EntityManagerInterface::class);
        $this->em = $em;
        $comment = (new DiscussionComment())->setReference('demo');
        $this->visitor->method('getToken')->willReturn('visitor-1');
        $this->visitor->method('isLoggedIn')->willReturn(false);
        $this->spamChecker->method('reactionRetryAfter')->willReturn(null);
        $this->reactions->method('findOneFor')->willReturn(null);
        // Snapshot before the add has no row for this visitor; +1 after.
        $this->reactions->method('summaryFor')->willReturn([0 => []]);
        $em->expects(self::once())->method('persist')->with(
            self::isInstanceOf(DiscussionReaction::class)
        );

        $result = $this->manager()->toggleReaction($comment, '👍', $this->request());

        self::assertTrue($result['mine']);
        self::assertSame(1, $result['count']);
    }

    public function testToggleReactionRemovesWhenPresent(): void
    {
        $em = $this->createMock(EntityManagerInterface::class);
        $this->em = $em;
        $comment = (new DiscussionComment())->setReference('demo');
        $existing = (new DiscussionReaction())->setComment($comment)->setEmoji('👍')->setVisitorToken('visitor-1');
        $this->visitor->method('getToken')->willReturn('visitor-1');
        $this->reactions->method('findOneFor')->willReturn($existing);
        // Snapshot before the remove counts this visitor's row; -1 after.
        $this->reactions->method('summaryFor')->willReturn([0 => ['👍' => ['count' => 1, 'mine' => true]]]);
        $em->expects(self::once())->method('remove')->with($existing);

        $result = $this->manager()->toggleReaction($comment, '👍', $this->request());

        self::assertFalse($result['mine']);
        self::assertSame(0, $result['count']);
    }

    public function testConcurrentDuplicateAdditionIsTreatedAsSuccess(): void
    {
        $comment = (new DiscussionComment())->setReference('demo');
        $this->visitor->method('getToken')->willReturn('anon:abc');
        $this->visitor->method('isLoggedIn')->willReturn(false);
        $this->spamChecker->method('reactionRetryAfter')->willReturn(null);
        $this->reactions->method('findOneFor')->willReturn(null);
        $this->reactions->method('summaryFor')->willReturn([0 => ['👍' => ['count' => 2, 'mine' => false]]]);

        // A concurrent request inserts the identical row first, so our flush hits
        // the unique constraint. That must surface as success, not a 500.
        $driverException = self::createStub(Exception::class);
        $this->em->method('flush')->willThrowException(
            new UniqueConstraintViolationException($driverException, null)
        );

        $result = $this->manager()->toggleReaction($comment, '👍', $this->request());

        self::assertTrue($result['mine']);
        self::assertSame(3, $result['count'], 'The winning insert is reflected as +1 over the snapshot.');
    }

    public function testConcurrentDuplicateAdditionDoesNotDoubleCountWhenSnapshotAlreadySawWinner(): void
    {
        $comment = (new DiscussionComment())->setReference('demo');
        $this->visitor->method('getToken')->willReturn('anon:abc');
        $this->visitor->method('isLoggedIn')->willReturn(false);
        $this->spamChecker->method('reactionRetryAfter')->willReturn(null);
        $this->reactions->method('findOneFor')->willReturn(null);
        $this->reactions->method('summaryFor')->willReturn([0 => ['👍' => ['count' => 3, 'mine' => true]]]);

        // The duplicate row was inserted before our aggregate snapshot, so the
        // returned count must not add it a second time.
        $driverException = self::createStub(Exception::class);
        $this->em->method('flush')->willThrowException(
            new UniqueConstraintViolationException($driverException, null)
        );

        $result = $this->manager()->toggleReaction($comment, '👍', $this->request());

        self::assertTrue($result['mine']);
        self::assertSame(3, $result['count']);
    }

    public function testDisallowedReactionEmojiIsRejected(): void
    {
        $comment = (new DiscussionComment())->setReference('demo');

        $this->expectException(ValidationException::class);
        $this->manager()->toggleReaction($comment, '🚀', $this->request());
    }

    public function testReactionIsRejectedWhenDisabled(): void
    {
        $config = self::createStub(DiscussionConfig::class);
        $config->method('reactionsEnabled')->willReturn(false);
        $manager = new DiscussionManager($this->em, $this->comments, $this->reactions, $config, $this->spamChecker, $this->visitor, $this->thumbnails, 'test-ip-hash-key', new RoleHierarchy([]));

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('Reactions are disabled.');
        $manager->toggleReaction((new DiscussionComment())->setReference('demo'), '👍', $this->request());
    }

    public function testAnonymousReactionAdditionIsRejectedWhenFlooding(): void
    {
        $em = $this->createMock(EntityManagerInterface::class);
        $this->em = $em;
        $comment = (new DiscussionComment())->setReference('demo');
        $this->visitor->method('getToken')->willReturn('anon:abc');
        $this->visitor->method('isLoggedIn')->willReturn(false);
        $this->reactions->method('findOneFor')->willReturn(null);
        $this->spamChecker->method('reactionRetryAfter')->willReturn(7);
        // A throttled addition must never reach the database.
        $em->expects(self::never())->method('persist');

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('too quickly');
        $this->manager()->toggleReaction($comment, '👍', $this->request());
    }

    public function testLoggedInReactionAdditionSkipsFloodCheck(): void
    {
        $em = $this->createMock(EntityManagerInterface::class);
        $this->em = $em;
        $spamChecker = $this->createMock(SpamChecker::class);
        $this->spamChecker = $spamChecker;
        $comment = (new DiscussionComment())->setReference('demo');
        $this->visitor->method('getToken')->willReturn('user:1');
        $this->visitor->method('isLoggedIn')->willReturn(true);
        $this->reactions->method('findOneFor')->willReturn(null);
        $this->reactions->method('summaryFor')->willReturn([0 => ['👍' => ['count' => 1, 'mine' => true]]]);
        // Logged-in users cannot inflate counts, so the cap is never consulted.
        $spamChecker->expects(self::never())->method('reactionRetryAfter');
        $em->expects(self::once())->method('persist');

        $result = $this->manager()->toggleReaction($comment, '👍', $this->request());

        self::assertTrue($result['mine']);
    }

    public function testReactionRemovalCountsForTheLimit(): void
    {
        $em = $this->createMock(EntityManagerInterface::class);
        $this->em = $em;
        $spamChecker = $this->createMock(SpamChecker::class);
        $this->spamChecker = $spamChecker;
        $comment = (new DiscussionComment())->setReference('demo');
        $this->visitor->method('getToken')->willReturn('anon:abc');
        // Switching on and off writes to the database each time.
        $spamChecker->expects(self::once())->method('reactionRetryAfter')->willReturn(7);
        $em->expects(self::never())->method('remove');

        try {
            $this->manager()->toggleReaction($comment, '👍', $this->request());
            self::fail('Expected an exception.');
        } catch (RateLimitException $exception) {
            self::assertSame(7, $exception->getRetryAfter());
        }
    }

    public function testGetPagePaginatesRootsAndIncludesReplies(): void
    {
        $comments = $this->createMock(DiscussionCommentRepository::class);
        $this->comments = $comments;
        // perPage = 2; repository returns 3 roots (limit+1) so hasMore is true.
        $r5 = $this->comment(5);
        $r4 = $this->comment(4);
        $r3 = $this->comment(3);
        $reply = $this->comment(6, $r5);

        $comments->expects(self::once())
            ->method('findRootsPage')
            ->with('demo', null, 3, false)
            ->willReturn([$r5, $r4, $r3]);
        $comments->method('countReplies')->with([5, 4], false)->willReturn([5 => 1]);
        $comments->expects(self::once())
            ->method('findRepliesForRoots')
            ->with([5], false)
            ->willReturn([$reply]);
        $this->reactions->method('summaryFor')->willReturn([]);
        $this->visitor->method('getExistingToken')->willReturn('anon:abc');

        $page = $this->manager()->getPage('demo', null, 2, false);

        self::assertTrue($page['hasMore']);
        self::assertSame(4, $page['nextBefore'], 'Cursor is the oldest root id on the page.');
        self::assertCount(3, $page['comments'], 'Two roots plus one reply.');
        self::assertSame(6, $page['lastId']);
    }

    public function testGetPageReportsNoMoreWhenPageNotFull(): void
    {
        $this->comments->method('findRootsPage')->willReturn([$this->comment(2), $this->comment(1)]);
        $this->comments->method('findRepliesForRoots')->willReturn([]);
        $this->reactions->method('summaryFor')->willReturn([]);
        $this->visitor->method('getToken')->willReturn('anon:abc');

        $page = $this->manager()->getPage('demo', null, 5, false);

        self::assertFalse($page['hasMore']);
        self::assertCount(2, $page['comments']);
    }

    public function testPollingUsesBoundedBatchSize(): void
    {
        $comments = $this->createMock(DiscussionCommentRepository::class);
        $this->comments = $comments;
        $comments->expects(self::once())
            ->method('findThread')
            ->with('demo', 0, false, 100)
            ->willReturn([]);
        $this->reactions->method('summaryFor')->willReturn([]);
        $this->visitor->method('getToken')->willReturn('anon:abc');

        $thread = $this->manager()->getThread('demo', 0, false);

        self::assertSame([], $thread['comments']);
        self::assertSame(0, $thread['lastId']);
    }

    public function testGetThreadSerializesReturnedCommentsAndAdvancesLastId(): void
    {
        $comments = $this->createMock(DiscussionCommentRepository::class);
        $this->comments = $comments;
        $reactions = $this->createMock(DiscussionReactionRepository::class);
        $this->reactions = $reactions;
        $first = $this->comment(2);
        $second = $this->comment(5);
        $comments->expects(self::once())
            ->method('findThread')
            ->with('demo', 1, true, 100)
            ->willReturn([$first, $second]);
        $this->visitor->method('getExistingToken')->willReturn('anon:abc');
        $reactions->expects(self::once())
            ->method('summaryFor')
            ->with([2, 5], 'anon:abc')
            ->willReturn([5 => ['👍' => ['count' => 2, 'mine' => true]]]);

        $thread = $this->manager()->getThread('demo', 1, true);

        self::assertSame(5, $thread['lastId']);
        self::assertSame([2, 5], array_column($thread['comments'], 'id'));
        self::assertSame([['emoji' => '👍', 'count' => 2, 'mine' => true]], $thread['comments'][1]['reactions']);
    }

    public function testPollUpdatesIncludeRemovedCommentsAndCompleteReactionSnapshots(): void
    {
        $comments = $this->createMock(DiscussionCommentRepository::class);
        $this->comments = $comments;
        $reactions = $this->createMock(DiscussionReactionRepository::class);
        $this->reactions = $reactions;
        $comments->expects(self::once())
            ->method('findVisibleIds')
            ->with('demo', [3, 7], false)
            ->willReturn([3]);
        $this->visitor->method('getExistingToken')->willReturn('anon:abc');
        $reactions->expects(self::once())
            ->method('summaryFor')
            ->with([3], 'anon:abc')
            ->willReturn([
                3 => ['👍' => ['count' => 4, 'mine' => false]],
            ]);

        $updates = $this->manager()->getPollUpdates('demo', [3, 7], false);

        self::assertSame([
            'removedCommentIds' => [7],
            'reactionUpdates' => [[
                'commentId' => 3,
                'reactions' => [['emoji' => '👍', 'count' => 4, 'mine' => false]],
            ]],
        ], $updates);
    }

    public function testModeratorPollKeepsPendingCommentsVisible(): void
    {
        $comments = $this->createMock(DiscussionCommentRepository::class);
        $this->comments = $comments;
        $reactions = $this->createMock(DiscussionReactionRepository::class);
        $this->reactions = $reactions;
        $comments->expects(self::once())
            ->method('findVisibleIds')
            ->with('demo', [7], true)
            ->willReturn([7]);
        $this->visitor->method('getExistingToken')->willReturn('user:1');
        $reactions->expects(self::once())
            ->method('summaryFor')
            ->with([7], 'user:1')
            ->willReturn([]);

        $updates = $this->manager()->getPollUpdates('demo', [7], true);

        self::assertSame([], $updates['removedCommentIds']);
        self::assertSame([['commentId' => 7, 'reactions' => []]], $updates['reactionUpdates']);
    }

    private function comment(int $id, ?DiscussionComment $parent = null): DiscussionComment
    {
        $comment = (new DiscussionComment())
            ->setReference('demo')
            ->setAuthorName('A')
            ->setBody('b')
            ->setStatus(CommentStatus::Published);
        if ($parent !== null) {
            $comment->setParent($parent);
        }
        $property = new ReflectionProperty(DiscussionComment::class, 'id');
        $property->setValue($comment, $id);

        return $comment;
    }

    public function testAuthenticatedUserWithAvatarIncludesAvatarUrl(): void
    {
        $comments = $this->createMock(DiscussionCommentRepository::class);
        $this->comments = $comments;
        $thumbnails = $this->createMock(ThumbnailHelper::class);
        $this->thumbnails = $thumbnails;
        $user = self::createStub(User::class);
        $user->method('getId')->willReturn(7);
        $user->method('getDisplayName')->willReturn('Admin');
        $comments->expects(self::atLeastOnce())->method('findAuthors')->with([7])->willReturn([
            7 => ['username' => 'admin', 'avatar' => 'avatars/user-7.jpg', 'roles' => []],
        ]);

        $this->visitor->method('getUser')->willReturn($user);
        $this->spamChecker->method('isHoneypotTripped')->willReturn(false);
        $this->spamChecker->method('matchesSpamRegex')->willReturn(false);

        $thumbnails->expects(self::once())
            ->method('path')
            ->with('avatars/user-7.jpg', 64, 64, null, null, 'crop')
            ->willReturn('/thumbs/64×64×crop/avatars/user-7.jpg');

        $result = $this->manager()->createComment('demo', ['body' => 'Hi', 'authorName' => ''], $this->request());

        self::assertSame('published', $result['status']);
        self::assertNotNull($result['comment']);
        self::assertArrayHasKey('avatarUrl', $result['comment']);
        self::assertSame('/thumbs/64×64×crop/avatars/user-7.jpg', $result['comment']['avatarUrl']);
    }

    public function testAuthenticatedUserWithoutAvatarDoesNotIncludeAvatarUrl(): void
    {
        $thumbnails = $this->createMock(ThumbnailHelper::class);
        $this->thumbnails = $thumbnails;
        $user = self::createStub(User::class);
        $user->method('getId')->willReturn(7);
        $user->method('getDisplayName')->willReturn('Admin');
        $user->method('getAvatar')->willReturn(null);

        $this->visitor->method('getUser')->willReturn($user);
        $this->spamChecker->method('isHoneypotTripped')->willReturn(false);
        $this->spamChecker->method('matchesSpamRegex')->willReturn(false);

        $thumbnails->expects(self::never())->method('path');

        $result = $this->manager()->createComment('demo', ['body' => 'Hi', 'authorName' => ''], $this->request());

        self::assertSame('published', $result['status']);
        self::assertNotNull($result['comment']);
        self::assertArrayNotHasKey('avatarUrl', $result['comment']);
    }

    public function testAuthenticatedUserWithEmptyAvatarDoesNotIncludeAvatarUrl(): void
    {
        $thumbnails = $this->createMock(ThumbnailHelper::class);
        $this->thumbnails = $thumbnails;
        $user = self::createStub(User::class);
        $user->method('getId')->willReturn(7);
        $user->method('getDisplayName')->willReturn('Admin');
        $user->method('getAvatar')->willReturn('');

        $this->visitor->method('getUser')->willReturn($user);
        $this->spamChecker->method('isHoneypotTripped')->willReturn(false);
        $this->spamChecker->method('matchesSpamRegex')->willReturn(false);

        $thumbnails->expects(self::never())->method('path');

        $result = $this->manager()->createComment('demo', ['body' => 'Hi', 'authorName' => ''], $this->request());

        self::assertSame('published', $result['status']);
        self::assertNotNull($result['comment']);
        self::assertArrayNotHasKey('avatarUrl', $result['comment']);
    }

    public function testAnonymousUserNeverIncludesAvatarUrl(): void
    {
        $thumbnails = $this->createMock(ThumbnailHelper::class);
        $this->thumbnails = $thumbnails;
        $this->visitor->method('getUser')->willReturn(null);
        $this->spamChecker->method('isHoneypotTripped')->willReturn(false);
        $this->spamChecker->method('matchesSpamRegex')->willReturn(false);
        $this->spamChecker->method('commentRetryAfter')->willReturn(null);

        $thumbnails->expects(self::never())->method('path');

        $result = $this->manager()->createComment('demo', ['body' => 'Hello', 'authorName' => 'Jo'], $this->request());

        self::assertSame('published', $result['status']);
        self::assertNotNull($result['comment']);
        self::assertArrayNotHasKey('avatarUrl', $result['comment']);
    }
}
