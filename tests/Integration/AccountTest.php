<?php

declare(strict_types=1);

namespace Bolt\Discussion\Tests\Integration;

use Bolt\Discussion\Controller\Backend\DiscussionAdminController;
use Bolt\Discussion\Enum\CommentStatus;
use Bolt\Discussion\Tests\Support\TestApp;
use Bolt\Discussion\Twig\DiscussionExtension;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * Comments of people who are logged in: under which name, with which badge, and what a
 * moderator sees of the account.
 */
class AccountTest extends TestCase
{
    private const BADGE = 'bolt-discussion__badge--staff';

    public function testLoggedInUserPostsUnderTheNameOfTheAccount(): void
    {
        $app = new TestApp(['require_signed_reference' => false], user: TestApp::user('mallory', roles: ['ROLE_USER']), granted: ['ROLE_USER']);

        $response = $app->api()->create('demo', $app->post('/x', ['body' => 'An official notice', 'authorName' => 'Jane Editor']));

        self::assertSame(201, $response->getStatusCode());
        self::assertSame(['Mallory'], $app->em->getConnection()->fetchFirstColumn('SELECT authorName FROM bolt_discussion_comment'));
        self::assertStringNotContainsString('Jane', (string) $response->getContent());
    }

    /**
     * @return iterable<string, array{list<string>, bool}>
     */
    public static function roles(): iterable
    {
        yield 'member' => [['ROLE_USER'], false];
        yield 'account without a role' => [[], false];
        yield 'editor' => [['ROLE_EDITOR'], true];
        yield 'administrator, who is also an editor' => [['ROLE_ADMIN'], true];
    }

    /**
     * @param list<string> $roles
     */
    #[DataProvider('roles')]
    public function testOnlyThoseWhoMayModerateGetTheStaffBadge(array $roles, bool $isStaff): void
    {
        $app = new TestApp(['require_signed_reference' => false]);
        $author = TestApp::user('jane', roles: $roles);
        $app->save($author);
        $comment = $app->comment('Hello', author: 'Jane')->setAuthor($author);
        $app->save($comment);
        $app->em->clear();

        $app->enter(Request::create('/'));
        $html = $app->get(DiscussionExtension::class)->render($app->twig, 'demo');
        self::assertSame($isStaff, str_contains($html, self::BADGE));

        // The script shows the badge for the same comments.
        $list = $app->api()->list('demo', $app->enter(Request::create('/x')));
        self::assertStringContainsString($isStaff ? '"authenticated":true' : '"authenticated":false', (string) $list->getContent());
    }

    public function testOnlyAnonymousVisitorsAreAskedForAName(): void
    {
        foreach ([
            'visitor' => [new TestApp(), true],
            'member' => [new TestApp(user: TestApp::user('mallory')), false],
            'editor' => [new TestApp(user: TestApp::user('jane'), granted: ['ROLE_EDITOR']), false],
        ] as $who => [$app, $hasField]) {
            $app->enter(Request::create('/'));
            $html = $app->get(DiscussionExtension::class)->render($app->twig, 'demo');
            self::assertSame($hasField, str_contains($html, 'data-bd-name'), $who);
        }
    }

    public function testModeratorSeesTheAccountOfAComment(): void
    {
        $app = new TestApp();
        $author = TestApp::user('mallory');
        $app->save($author);
        // Written before the name of the account was the only one.
        $app->save($app->comment('Notice', author: 'Jane Editor', status: CommentStatus::Pending)->setAuthor($author));
        $app->em->clear();
        $controller = $app->get(DiscussionAdminController::class);

        $thread = (string) $controller->thread('demo', $app->enter(Request::create('/x')))->getContent();
        self::assertStringContainsString('Jane Editor', $thread);
        self::assertStringContainsString('mallory', $thread);
        self::assertStringContainsString('mallory', (string) $controller->pending($app->enter(Request::create('/x')))->getContent());
    }

    public function testModerationScreensDoNotQueryForEveryAccount(): void
    {
        $count = [];
        foreach ([1, 10] as $accounts) {
            $app = new TestApp();
            for ($i = 0; $i < 10; ++$i) {
                $author = TestApp::user('user' . $i);
                $app->save($author);
                $app->save($app->comment('Hello', status: CommentStatus::Pending)->setAuthor($i < $accounts ? $author : $app->em->find($author::class, 1)));
            }
            $app->em->clear();
            $controller = $app->get(DiscussionAdminController::class);

            $count[$accounts] = array_map(count(...), [
                $app->queries->during(static fn () => $controller->thread('demo', $app->enter(Request::create('/x')))),
                $app->queries->during(static function () use ($app, $controller): void {
                    $app->em->clear();
                    $controller->pending($app->enter(Request::create('/x')));
                }),
            ]);
        }

        self::assertSame($count[1], $count[10]);
    }
}
