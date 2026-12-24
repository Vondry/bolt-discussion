<?php

declare(strict_types=1);

namespace Bolt\Discussion\Tests\Controller;

use Bolt\Configuration\Config;
use Bolt\Discussion\Controller\Api\DiscussionApiController;
use Bolt\Discussion\Entity\DiscussionComment;
use Bolt\Discussion\Enum\CommentStatus;
use Bolt\Discussion\Exception\ValidationException;
use Bolt\Discussion\Service\DiscussionConfig;
use Bolt\Discussion\Service\DiscussionManager;
use Bolt\Discussion\Service\ReferenceSigner;
use Bolt\Discussion\Service\VisitorTokenProvider;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

class DiscussionApiControllerTest extends TestCase
{
    private DiscussionManager&Stub $manager;
    private VisitorTokenProvider&Stub $visitor;
    private CsrfTokenManagerInterface&Stub $csrfTokenManager;
    private TranslatorInterface&Stub $translator;

    protected function setUp(): void
    {
        $this->manager = self::createStub(DiscussionManager::class);
        $this->visitor = self::createStub(VisitorTokenProvider::class);
        $this->csrfTokenManager = self::createStub(CsrfTokenManagerInterface::class);
        $this->translator = self::createStub(TranslatorInterface::class);
        $this->translator->method('trans')->willReturnCallback(
            static fn (string $key, array $params = []): string => strtr($key, $params)
        );
    }

    public function testCsrfTokenReturnsFreshNonCacheableToken(): void
    {
        $visitor = $this->createMock(VisitorTokenProvider::class);
        $this->visitor = $visitor;
        $csrfTokenManager = $this->createMock(CsrfTokenManagerInterface::class);
        $this->csrfTokenManager = $csrfTokenManager;
        $visitor->expects(self::once())->method('applyCookie');
        $csrfTokenManager->expects(self::once())
            ->method('getToken')
            ->with('bolt_discussion')
            ->willReturn(new CsrfToken('bolt_discussion', 'fresh-token'));

        $response = $this->controller(csrfValid: true)->csrfToken(Request::create('/discussion/api/csrf/token'));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['token' => 'fresh-token'], json_decode((string) $response->getContent(), true));
        self::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
    }

    public function testListRejectsInvalidSinceCursor(): void
    {
        $visitor = $this->createMock(VisitorTokenProvider::class);
        $this->visitor = $visitor;
        $visitor->method('isModerator')->willReturn(false);
        $visitor->expects(self::once())->method('applyCookie');

        $controller = $this->controller(csrfValid: true);
        $response = $controller->list('demo', Request::create('/discussion/api/demo?since=nope'));

        self::assertSame(400, $response->getStatusCode());
        self::assertSame(['error' => 'Invalid polling cursor.'], json_decode((string) $response->getContent(), true));
    }

    public function testInitialListReturnsPaginatedPageForModerators(): void
    {
        $manager = $this->createMock(DiscussionManager::class);
        $this->manager = $manager;
        $visitor = $this->createMock(VisitorTokenProvider::class);
        $this->visitor = $visitor;
        $visitor->method('isModerator')->willReturn(true);
        $visitor->expects(self::once())->method('applyCookie');
        $manager->expects(self::once())
            ->method('getPage')
            ->with('demo', 50, 5, true)
            ->willReturn([
                'comments' => [],
                'lastId' => 0,
                'hasMore' => false,
                'nextBefore' => null,
                'serverTime' => '2026-06-23T10:00:00+00:00',
            ]);

        $response = $this->controller(csrfValid: true)->list(
            'demo',
            Request::create('/discussion/api/demo?before=50&per_page=5')
        );
        $payload = json_decode((string) $response->getContent(), true);

        self::assertSame(200, $response->getStatusCode());
        self::assertIsArray($payload);
        self::assertTrue($payload['canModerate']);
    }

    public function testPollingWithoutSyncIdsOnlyFetchesNewComments(): void
    {
        $manager = $this->createMock(DiscussionManager::class);
        $this->manager = $manager;
        $visitor = $this->createMock(VisitorTokenProvider::class);
        $this->visitor = $visitor;
        $visitor->method('isModerator')->willReturn(false);
        $visitor->expects(self::once())->method('applyCookie');
        $manager->expects(self::once())
            ->method('getThread')
            ->with('demo', 12, false)
            ->willReturn([
                'comments' => [],
                'lastId' => 12,
                'serverTime' => '2026-06-23T10:00:00+00:00',
            ]);
        $manager->expects(self::never())->method('getPollUpdates');

        $response = $this->controller(csrfValid: true)->list('demo', Request::create('/discussion/api/demo?since=12'));

        self::assertSame(200, $response->getStatusCode());
    }

    public function testPollingIncludesVisibilityAndReactionUpdatesForLoadedComments(): void
    {
        $manager = $this->createMock(DiscussionManager::class);
        $this->manager = $manager;
        $visitor = $this->createMock(VisitorTokenProvider::class);
        $this->visitor = $visitor;
        $visitor->method('isModerator')->willReturn(false);
        $visitor->expects(self::once())->method('applyCookie');
        $manager->expects(self::once())
            ->method('getThread')
            ->with('demo', 12, false)
            ->willReturn([
                'comments' => [],
                'lastId' => 12,
                'serverTime' => '2026-06-23T10:00:00+00:00',
            ]);
        $manager->expects(self::once())
            ->method('getPollUpdates')
            ->with('demo', [3, 7], false)
            ->willReturn([
                'removedCommentIds' => [7],
                'reactionUpdates' => [[
                    'commentId' => 3,
                    'reactions' => [['emoji' => '👍', 'count' => 2, 'mine' => false]],
                ]],
            ]);

        $controller = $this->controller(csrfValid: true);
        $response = $controller->list('demo', Request::create('/discussion/api/demo?since=12&sync_ids=3,7,3'));
        $payload = json_decode((string) $response->getContent(), true);

        self::assertSame(200, $response->getStatusCode());
        self::assertIsArray($payload);
        self::assertSame([7], $payload['removedCommentIds']);
        self::assertSame([[
            'commentId' => 3,
            'reactions' => [['emoji' => '👍', 'count' => 2, 'mine' => false]],
        ]], $payload['reactionUpdates']);
    }

    public function testPollingRejectsInvalidSyncIdsBeforeQuerying(): void
    {
        $manager = $this->createMock(DiscussionManager::class);
        $this->manager = $manager;
        $visitor = $this->createMock(VisitorTokenProvider::class);
        $this->visitor = $visitor;
        $visitor->method('isModerator')->willReturn(false);
        $visitor->expects(self::once())->method('applyCookie');
        $manager->expects(self::never())->method('getThread');
        $manager->expects(self::never())->method('getPollUpdates');

        $controller = $this->controller(csrfValid: true);
        $response = $controller->list('demo', Request::create('/discussion/api/demo?since=12&sync_ids=3,nope'));

        self::assertSame(400, $response->getStatusCode());
        self::assertSame(
            ['error' => 'Invalid comment polling request.'],
            json_decode((string) $response->getContent(), true)
        );
    }

    public function testPollingRejectsEmptySyncIds(): void
    {
        $manager = $this->createMock(DiscussionManager::class);
        $this->manager = $manager;
        $visitor = $this->createMock(VisitorTokenProvider::class);
        $this->visitor = $visitor;
        $visitor->method('isModerator')->willReturn(false);
        $visitor->expects(self::once())->method('applyCookie');
        $manager->expects(self::never())->method('getThread');

        $response = $this->controller(csrfValid: true)->list('demo', Request::create('/discussion/api/demo?since=12&sync_ids='));

        self::assertSame(400, $response->getStatusCode());
    }

    public function testPollingRejectsMoreThanOneHundredSyncIds(): void
    {
        $manager = $this->createMock(DiscussionManager::class);
        $this->manager = $manager;
        $visitor = $this->createMock(VisitorTokenProvider::class);
        $this->visitor = $visitor;
        $visitor->method('isModerator')->willReturn(false);
        $visitor->expects(self::once())->method('applyCookie');
        $manager->expects(self::never())->method('getThread');

        $response = $this->controller(csrfValid: true)->list(
            'demo',
            Request::create('/discussion/api/demo?since=12&sync_ids=' . implode(',', range(1, 101)))
        );

        self::assertSame(400, $response->getStatusCode());
    }

    public function testCreateRejectsInvalidCsrfToken(): void
    {
        $manager = $this->createMock(DiscussionManager::class);
        $this->manager = $manager;
        $visitor = $this->createMock(VisitorTokenProvider::class);
        $this->visitor = $visitor;
        $visitor->expects(self::once())->method('applyCookie');
        $manager->expects(self::never())->method('createComment');

        $controller = $this->controller(csrfValid: false);
        $request = Request::create(
            '/discussion/api/demo',
            'POST',
            server: ['CONTENT_TYPE' => 'application/json'],
            content: json_encode(['body' => 'Hello', '_token' => 'bad'], JSON_THROW_ON_ERROR)
        );

        $response = $controller->create('demo', $request);

        self::assertSame(400, $response->getStatusCode());
        self::assertSame(
            ['error' => 'Invalid security token. Please reload the page.', 'code' => 'invalid_csrf'],
            json_decode((string) $response->getContent(), true)
        );
    }

    public function testCreateRejectsMissingCsrfToken(): void
    {
        $manager = $this->createMock(DiscussionManager::class);
        $this->manager = $manager;
        $visitor = $this->createMock(VisitorTokenProvider::class);
        $this->visitor = $visitor;
        $visitor->expects(self::once())->method('applyCookie');
        $manager->expects(self::never())->method('createComment');

        $request = Request::create(
            '/discussion/api/demo',
            'POST',
            server: ['CONTENT_TYPE' => 'application/json'],
            content: json_encode(['body' => 'Hello'], JSON_THROW_ON_ERROR)
        );

        $response = $this->controller(csrfValid: false)->create('demo', $request);

        self::assertSame(400, $response->getStatusCode());
        self::assertSame(
            ['error' => 'Invalid security token. Please reload the page.', 'code' => 'invalid_csrf'],
            json_decode((string) $response->getContent(), true)
        );
    }

    public function testCreateRejectsNonScalarCsrfToken(): void
    {
        $manager = $this->createMock(DiscussionManager::class);
        $this->manager = $manager;
        $visitor = $this->createMock(VisitorTokenProvider::class);
        $this->visitor = $visitor;
        $visitor->expects(self::once())->method('applyCookie');
        $manager->expects(self::never())->method('createComment');

        $controller = $this->controller(csrfValid: false);
        $request = Request::create(
            '/discussion/api/demo',
            'POST',
            server: ['CONTENT_TYPE' => 'application/json'],
            content: json_encode(['body' => 'Hello', '_token' => ['bad']], JSON_THROW_ON_ERROR)
        );

        $response = $controller->create('demo', $request);

        self::assertSame(400, $response->getStatusCode());
        self::assertSame(
            ['error' => 'Invalid security token. Please reload the page.', 'code' => 'invalid_csrf'],
            json_decode((string) $response->getContent(), true)
        );
    }

    public function testCreateReturnsTranslatedValidationError(): void
    {
        $manager = $this->createMock(DiscussionManager::class);
        $this->manager = $manager;
        $visitor = $this->createMock(VisitorTokenProvider::class);
        $this->visitor = $visitor;
        $visitor->expects(self::once())->method('applyCookie');
        $manager->expects(self::once())
            ->method('createComment')
            ->with('demo', self::isArray(), self::isInstanceOf(Request::class))
            ->willThrowException(new ValidationException('Comment is too long (max %max% characters).', ['%max%' => 10]));

        $controller = $this->controller(csrfValid: true);
        $request = Request::create(
            '/discussion/api/demo',
            'POST',
            server: ['CONTENT_TYPE' => 'application/json'],
            content: json_encode(['body' => 'too long', '_token' => 'good'], JSON_THROW_ON_ERROR)
        );

        $response = $controller->create('demo', $request);

        self::assertSame(422, $response->getStatusCode());
        self::assertSame(
            ['error' => 'Comment is too long (max 10 characters).'],
            json_decode((string) $response->getContent(), true)
        );
    }

    public function testCreateAcceptsClassicFormPost(): void
    {
        $manager = $this->createMock(DiscussionManager::class);
        $this->manager = $manager;
        $visitor = $this->createMock(VisitorTokenProvider::class);
        $this->visitor = $visitor;
        $visitor->expects(self::once())->method('applyCookie');
        $expected = ['status' => 'published', 'comment' => ['id' => 1]];
        $manager->expects(self::once())
            ->method('createComment')
            ->with('demo', self::callback(static fn (array $input): bool => $input['body'] === 'Hello' && $input['_token'] === 'good'), self::isInstanceOf(Request::class))
            ->willReturn($expected);

        $request = Request::create('/discussion/api/demo', 'POST', [
            'body' => 'Hello',
            '_token' => 'good',
        ]);

        $response = $this->controller(csrfValid: true)->create('demo', $request);

        self::assertSame(201, $response->getStatusCode());
        self::assertSame($expected, json_decode((string) $response->getContent(), true));
    }

    public function testDeleteRejectsNonModerator(): void
    {
        $manager = $this->createMock(DiscussionManager::class);
        $this->manager = $manager;
        $visitor = $this->createMock(VisitorTokenProvider::class);
        $this->visitor = $visitor;
        $comment = (new DiscussionComment())->setReference('demo')->setStatus(CommentStatus::Published);

        $visitor->method('isModerator')->willReturn(false);
        $visitor->expects(self::once())->method('applyCookie');
        $manager->expects(self::never())->method('deleteComment');

        $controller = $this->controller(csrfValid: true);
        $response = $controller->delete($comment, Request::create('/discussion/api/comment/1', 'DELETE'));

        self::assertSame(403, $response->getStatusCode());
        self::assertSame(['error' => 'Not authorised.'], json_decode((string) $response->getContent(), true));
    }

    public function testDeleteRejectsInvalidCsrfHeader(): void
    {
        $manager = $this->createMock(DiscussionManager::class);
        $this->manager = $manager;
        $visitor = $this->createMock(VisitorTokenProvider::class);
        $this->visitor = $visitor;
        $comment = (new DiscussionComment())->setReference('demo')->setStatus(CommentStatus::Published);

        $visitor->method('isModerator')->willReturn(true);
        $visitor->expects(self::once())->method('applyCookie');
        $manager->expects(self::never())->method('deleteComment');

        $controller = $this->controller(csrfValid: false);
        $request = Request::create('/discussion/api/comment/1', 'DELETE');
        $request->headers->set('X-CSRF-Token', 'bad');

        $response = $controller->delete($comment, $request);

        self::assertSame(400, $response->getStatusCode());
        self::assertSame(
            ['error' => 'Invalid security token.', 'code' => 'invalid_csrf'],
            json_decode((string) $response->getContent(), true)
        );
    }

    public function testDeleteCallsManagerForModeratorWithValidCsrf(): void
    {
        $manager = $this->createMock(DiscussionManager::class);
        $this->manager = $manager;
        $visitor = $this->createMock(VisitorTokenProvider::class);
        $this->visitor = $visitor;
        $comment = (new DiscussionComment())->setReference('demo')->setStatus(CommentStatus::Published);
        $this->setCommentId($comment, 33);

        $visitor->method('isModerator')->willReturn(true);
        $visitor->expects(self::once())->method('applyCookie');
        $manager->expects(self::once())->method('deleteComment')->with($comment);

        $request = Request::create('/discussion/api/comment/33', 'DELETE');
        $request->headers->set('X-CSRF-Token', 'good');

        $response = $this->controller(csrfValid: true)->delete($comment, $request);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['status' => 'deleted', 'id' => 33], json_decode((string) $response->getContent(), true));
    }

    public function testReactionRejectsNonPublishedComment(): void
    {
        $manager = $this->createMock(DiscussionManager::class);
        $this->manager = $manager;
        $visitor = $this->createMock(VisitorTokenProvider::class);
        $this->visitor = $visitor;
        $comment = (new DiscussionComment())->setReference('demo')->setStatus(CommentStatus::Pending);

        $visitor->expects(self::once())->method('applyCookie');
        $manager->expects(self::never())->method('toggleReaction');

        $controller = $this->controller(csrfValid: true);
        $response = $controller->reaction($comment, Request::create('/discussion/api/comment/1/reaction', 'POST'));

        self::assertSame(404, $response->getStatusCode());
        self::assertSame(['error' => 'Comment not available.'], json_decode((string) $response->getContent(), true));
    }

    public function testReactionRejectsInvalidCsrfToken(): void
    {
        $manager = $this->createMock(DiscussionManager::class);
        $this->manager = $manager;
        $visitor = $this->createMock(VisitorTokenProvider::class);
        $this->visitor = $visitor;
        $comment = (new DiscussionComment())->setReference('demo')->setStatus(CommentStatus::Published);

        $visitor->expects(self::once())->method('applyCookie');
        $manager->expects(self::never())->method('toggleReaction');

        $controller = $this->controller(csrfValid: false);
        $request = Request::create(
            '/discussion/api/comment/1/reaction',
            'POST',
            server: ['CONTENT_TYPE' => 'application/json'],
            content: json_encode(['emoji' => '👍', '_token' => 'bad'], JSON_THROW_ON_ERROR)
        );

        $response = $controller->reaction($comment, $request);

        self::assertSame(400, $response->getStatusCode());
        self::assertSame(
            ['error' => 'Invalid security token.', 'code' => 'invalid_csrf'],
            json_decode((string) $response->getContent(), true)
        );
    }

    public function testReactionReturnsTranslatedValidationError(): void
    {
        $manager = $this->createMock(DiscussionManager::class);
        $this->manager = $manager;
        $visitor = $this->createMock(VisitorTokenProvider::class);
        $this->visitor = $visitor;
        $comment = (new DiscussionComment())->setReference('demo')->setStatus(CommentStatus::Published);

        $visitor->expects(self::once())->method('applyCookie');
        $manager->expects(self::once())
            ->method('toggleReaction')
            ->with($comment, '🚀', self::isInstanceOf(Request::class))
            ->willThrowException(new ValidationException('Unknown reaction.'));

        $request = Request::create(
            '/discussion/api/comment/1/reaction',
            'POST',
            server: ['CONTENT_TYPE' => 'application/json'],
            content: json_encode(['emoji' => '🚀', '_token' => true], JSON_THROW_ON_ERROR)
        );

        $response = $this->controller(csrfValid: true)->reaction($comment, $request);

        self::assertSame(422, $response->getStatusCode());
        self::assertSame(['error' => 'Unknown reaction.'], json_decode((string) $response->getContent(), true));
    }

    public function testReactionReturnsToggleResult(): void
    {
        $manager = $this->createMock(DiscussionManager::class);
        $this->manager = $manager;
        $visitor = $this->createMock(VisitorTokenProvider::class);
        $this->visitor = $visitor;
        $comment = (new DiscussionComment())->setReference('demo')->setStatus(CommentStatus::Published);

        $visitor->expects(self::once())->method('applyCookie');
        $manager->expects(self::once())
            ->method('toggleReaction')
            ->with($comment, '👍', self::isInstanceOf(Request::class))
            ->willReturn(['commentId' => 1, 'emoji' => '👍', 'count' => 2, 'mine' => true]);

        $request = Request::create(
            '/discussion/api/comment/1/reaction',
            'POST',
            server: ['CONTENT_TYPE' => 'application/json'],
            content: json_encode(['emoji' => '👍', '_token' => 'good'], JSON_THROW_ON_ERROR)
        );

        $response = $this->controller(csrfValid: true)->reaction($comment, $request);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(
            ['commentId' => 1, 'emoji' => '👍', 'count' => 2, 'mine' => true],
            json_decode((string) $response->getContent(), true)
        );
    }

    private function controller(bool $csrfValid): DiscussionApiController
    {
        return new class(self::createStub(Config::class), $this->manager, $this->visitor, $this->csrfTokenManager, $this->translator, self::createStub(DiscussionConfig::class), new ReferenceSigner('secret'), 'en|cs', $csrfValid) extends DiscussionApiController {
            public function __construct(
                Config $config,
                DiscussionManager $manager,
                VisitorTokenProvider $visitor,
                CsrfTokenManagerInterface $csrfTokenManager,
                TranslatorInterface $translator,
                DiscussionConfig $discussionConfig,
                ReferenceSigner $signer,
                string $locales,
                private readonly bool $csrfValid,
            ) {
                parent::__construct($config, $manager, $visitor, $csrfTokenManager, $translator, $discussionConfig, $signer, $locales);
            }

            protected function isCsrfTokenValid(string $id, ?string $token): bool
            {
                return $this->csrfValid;
            }
        };
    }

    private function setCommentId(DiscussionComment $comment, int $id): void
    {
        $property = new ReflectionProperty(DiscussionComment::class, 'id');
        $property->setValue($comment, $id);
    }
}
