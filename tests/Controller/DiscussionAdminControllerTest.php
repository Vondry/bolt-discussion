<?php

declare(strict_types=1);

namespace Bolt\Discussion\Tests\Controller;

use Bolt\Discussion\Controller\Backend\DiscussionAdminController;
use Bolt\Discussion\Entity\DiscussionComment;
use Bolt\Discussion\Enum\CommentStatus;
use Bolt\Discussion\Repository\DiscussionCommentRepository;
use Bolt\Discussion\Repository\DiscussionReactionRepository;
use Bolt\Discussion\Service\CountLabel;
use Bolt\Discussion\Service\DiscussionManager;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

class DiscussionAdminControllerTest extends TestCase
{
    private DiscussionManager&Stub $manager;
    private DiscussionCommentRepository&Stub $comments;
    private DiscussionReactionRepository&Stub $reactions;
    private TranslatorInterface&Stub $translator;
    private UrlGeneratorInterface&Stub $urlGenerator;
    private Session $session;
    private RequestStack $requestStack;

    protected function setUp(): void
    {
        $this->manager = self::createStub(DiscussionManager::class);
        $this->comments = self::createStub(DiscussionCommentRepository::class);
        $this->reactions = self::createStub(DiscussionReactionRepository::class);
        $this->translator = self::createStub(TranslatorInterface::class);
        $this->urlGenerator = self::createStub(UrlGeneratorInterface::class);
        $this->session = new Session(new MockArraySessionStorage());
        $this->requestStack = new RequestStack();

        $this->translator->method('trans')->willReturnCallback(
            static fn (string $key, array $params = []): string => match ($key) {
                'reply_count.one' => '%count% reply',
                'reply_count.other' => '%count% replies',
                default => strtr($key, $params),
            }
        );
    }

    public function testInvalidCsrfTokenRedirectsWithDangerFlash(): void
    {
        $manager = $this->createMock(DiscussionManager::class);
        $this->manager = $manager;
        $urlGenerator = $this->createMock(UrlGeneratorInterface::class);
        $this->urlGenerator = $urlGenerator;
        $comment = (new DiscussionComment())->setReference('demo')->setStatus(CommentStatus::Published);

        $manager->expects(self::never())->method('deleteComment');
        $urlGenerator->expects(self::once())
            ->method('generate')
            ->with('bolt_discussion_admin_thread', ['reference' => 'demo'], UrlGeneratorInterface::ABSOLUTE_PATH)
            ->willReturn('/extension/discussion/view/demo');

        $controller = $this->controller(csrfValid: false);
        $request = Request::create('/extension/discussion/comment/1/delete', 'POST', ['_token' => 'bad']);
        $request->setSession($this->session);
        $this->requestStack->push($request);

        try {
            $response = $controller->action($comment, 'delete', $request);
        } finally {
            $this->requestStack->pop();
        }

        self::assertSame('/extension/discussion/view/demo', $response->getTargetUrl());
        self::assertSame(['Invalid security token.'], $this->session->getFlashBag()->peek('danger'));
    }

    public function testDeleteActionCallsManagerAndRedirects(): void
    {
        $manager = $this->createMock(DiscussionManager::class);
        $this->manager = $manager;
        $urlGenerator = $this->createMock(UrlGeneratorInterface::class);
        $this->urlGenerator = $urlGenerator;
        $comment = (new DiscussionComment())->setReference('demo')->setStatus(CommentStatus::Published);
        $this->setCommentId($comment, 7);

        $manager->expects(self::once())->method('deleteComment')->with($comment);
        $urlGenerator->expects(self::once())
            ->method('generate')
            ->with('bolt_discussion_admin_thread', ['reference' => 'demo'], UrlGeneratorInterface::ABSOLUTE_PATH)
            ->willReturn('/extension/discussion/view/demo');

        $controller = $this->controller(csrfValid: true);
        $request = Request::create('/extension/discussion/comment/7/delete', 'POST', ['_token' => 'good']);
        $request->setSession($this->session);
        $this->requestStack->push($request);

        try {
            $response = $controller->action($comment, 'delete', $request);
        } finally {
            $this->requestStack->pop();
        }

        self::assertSame('/extension/discussion/view/demo', $response->getTargetUrl());
        self::assertSame(['Comment #7 deleted.'], $this->session->getFlashBag()->peek('success'));
    }

    public function testRestoreActionPublishesComment(): void
    {
        $manager = $this->createMock(DiscussionManager::class);
        $this->manager = $manager;
        $urlGenerator = $this->createMock(UrlGeneratorInterface::class);
        $this->urlGenerator = $urlGenerator;
        $comment = (new DiscussionComment())->setReference('demo')->setStatus(CommentStatus::Pending);
        $this->setCommentId($comment, 8);

        $manager->expects(self::once())->method('setStatus')->with($comment, CommentStatus::Published);
        $urlGenerator->expects(self::once())
            ->method('generate')
            ->with('bolt_discussion_admin_thread', ['reference' => 'demo'], UrlGeneratorInterface::ABSOLUTE_PATH)
            ->willReturn('/extension/discussion/view/demo');

        $controller = $this->controller(csrfValid: true);
        $request = Request::create('/extension/discussion/comment/8/restore', 'POST', ['_token' => 'good']);
        $request->setSession($this->session);
        $this->requestStack->push($request);

        try {
            $response = $controller->action($comment, 'restore', $request);
        } finally {
            $this->requestStack->pop();
        }

        self::assertSame('/extension/discussion/view/demo', $response->getTargetUrl());
        self::assertSame(['Comment #8 approved.'], $this->session->getFlashBag()->peek('success'));
    }

    public function testSpamActionMarksCommentAsSpam(): void
    {
        $manager = $this->createMock(DiscussionManager::class);
        $this->manager = $manager;
        $urlGenerator = $this->createMock(UrlGeneratorInterface::class);
        $this->urlGenerator = $urlGenerator;
        $comment = (new DiscussionComment())->setReference('demo')->setStatus(CommentStatus::Published);
        $this->setCommentId($comment, 9);

        $manager->expects(self::once())->method('setStatus')->with($comment, CommentStatus::Spam);
        $urlGenerator->expects(self::once())
            ->method('generate')
            ->with('bolt_discussion_admin_thread', ['reference' => 'demo'], UrlGeneratorInterface::ABSOLUTE_PATH)
            ->willReturn('/extension/discussion/view/demo');

        $controller = $this->controller(csrfValid: true);
        $request = Request::create('/extension/discussion/comment/9/spam', 'POST', ['_token' => 'good']);
        $request->setSession($this->session);
        $this->requestStack->push($request);

        try {
            $response = $controller->action($comment, 'spam', $request);
        } finally {
            $this->requestStack->pop();
        }

        self::assertSame('/extension/discussion/view/demo', $response->getTargetUrl());
        self::assertSame(['Comment #9 marked as spam.'], $this->session->getFlashBag()->peek('success'));
    }

    public function testUnknownActionIsRejected(): void
    {
        $manager = $this->createMock(DiscussionManager::class);
        $this->manager = $manager;
        $comment = (new DiscussionComment())->setReference('demo')->setStatus(CommentStatus::Published);
        $manager->expects(self::never())->method('deleteComment');
        $manager->expects(self::never())->method('setStatus');

        $controller = $this->controller(csrfValid: true);
        $request = Request::create('/extension/discussion/comment/9/unknown', 'POST', ['_token' => 'good']);
        $request->setSession($this->session);

        $this->expectException(BadRequestHttpException::class);
        $controller->action($comment, 'unknown', $request);
    }

    public function testRedirectUsesPostedReferenceWhenProvided(): void
    {
        $manager = $this->createMock(DiscussionManager::class);
        $this->manager = $manager;
        $urlGenerator = $this->createMock(UrlGeneratorInterface::class);
        $this->urlGenerator = $urlGenerator;
        $comment = (new DiscussionComment())->setReference('demo')->setStatus(CommentStatus::Published);
        $this->setCommentId($comment, 10);

        $manager->expects(self::once())->method('deleteComment')->with($comment);
        $urlGenerator->expects(self::once())
            ->method('generate')
            ->with('bolt_discussion_admin_thread', ['reference' => 'demo.thread-2'], UrlGeneratorInterface::ABSOLUTE_PATH)
            ->willReturn('/extension/discussion/view/demo.thread-2');

        $controller = $this->controller(csrfValid: true);
        $request = Request::create('/extension/discussion/comment/10/delete', 'POST', [
            '_token' => 'good',
            'reference' => 'demo.thread-2',
        ]);
        $request->setSession($this->session);
        $this->requestStack->push($request);

        try {
            $response = $controller->action($comment, 'delete', $request);
        } finally {
            $this->requestStack->pop();
        }

        self::assertSame('/extension/discussion/view/demo.thread-2', $response->getTargetUrl());
        self::assertSame(['Comment #10 deleted.'], $this->session->getFlashBag()->peek('success'));
    }

    public function testRedirectFallsBackToCommentReferenceWhenPostedOneIsMalformed(): void
    {
        $manager = $this->createMock(DiscussionManager::class);
        $this->manager = $manager;
        $urlGenerator = $this->createMock(UrlGeneratorInterface::class);
        $this->urlGenerator = $urlGenerator;
        $comment = (new DiscussionComment())->setReference('demo')->setStatus(CommentStatus::Published);
        $this->setCommentId($comment, 11);

        $manager->expects(self::once())->method('deleteComment')->with($comment);
        // A malformed posted reference must not reach route generation; the
        // comment's own valid reference is used instead.
        $urlGenerator->expects(self::once())
            ->method('generate')
            ->with('bolt_discussion_admin_thread', ['reference' => 'demo'], UrlGeneratorInterface::ABSOLUTE_PATH)
            ->willReturn('/extension/discussion/view/demo');

        $controller = $this->controller(csrfValid: true);
        $request = Request::create('/extension/discussion/comment/11/delete', 'POST', [
            '_token' => 'good',
            'reference' => 'bad/../reference space',
        ]);
        $request->setSession($this->session);
        $this->requestStack->push($request);

        try {
            $response = $controller->action($comment, 'delete', $request);
        } finally {
            $this->requestStack->pop();
        }

        self::assertSame('/extension/discussion/view/demo', $response->getTargetUrl());
    }

    private function controller(bool $csrfValid): DiscussionAdminController
    {
        return new class($this->manager, $this->comments, $this->reactions, $this->translator, $this->urlGenerator, $this->requestStack, $csrfValid) extends DiscussionAdminController {
            public function __construct(
                DiscussionManager $manager,
                DiscussionCommentRepository $comments,
                DiscussionReactionRepository $reactions,
                TranslatorInterface $translator,
                UrlGeneratorInterface $urlGenerator,
                RequestStack $requestStack,
                private readonly bool $csrfValid,
            ) {
                parent::__construct($manager, $comments, $reactions, $translator, new CountLabel($translator));
                $this->setContainer(new TestControllerContainer($urlGenerator, $requestStack));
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
