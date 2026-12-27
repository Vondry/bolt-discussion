<?php

declare(strict_types=1);

namespace Bolt\Discussion\Tests\Integration;

use Bolt\Discussion\Enum\CommentStatus;
use Bolt\Discussion\Tests\Support\RecordingCsrfTokenManager;
use Bolt\Discussion\Tests\Support\TestApp;
use Bolt\Discussion\Twig\DiscussionExtension;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * What the public API accepts from anybody, with the extension's real services and a database.
 */
class ApiSecurityTest extends TestCase
{
    private const UNSIGNED = ['require_signed_reference' => false];

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function invalidText(): iterable
    {
        yield 'invalid byte in the text' => ['body', "Hello \xC3 there"];
        yield 'NUL in the text' => ['body', "Hello \0 there"];
        yield 'invalid byte in the name' => ['authorName', "Jo\xFF"];
    }

    #[DataProvider('invalidText')]
    public function testFormPostThatIsNotUtf8IsRefused(string $field, string $value): void
    {
        $app = new TestApp(self::UNSIGNED);
        $request = $app->enter(Request::create('/discussion/api/demo', 'POST', [
            $field => $value,
        ] + [
            'body' => 'Hello',
            'authorName' => 'Jo',
            '_token' => RecordingCsrfTokenManager::TOKEN,
        ], server: ['REMOTE_ADDR' => '203.0.113.5']));

        self::assertSame(422, $app->api()->create('demo', $request)->getStatusCode());
        self::assertSame(0, $this->storedComments($app));
    }

    /**
     * @return iterable<string, array{array<string, string>, string}>
     */
    public static function endlessSpaces(): iterable
    {
        yield 'text' => [['body' => 'Hi' . str_repeat(' ', 2000)], 'Comment is too long (max 2000 characters).'];
        yield 'name' => [['authorName' => str_repeat(' ', 200) . 'Jo'], 'Please provide your name.'];
        yield 'comment to reply to' => [['parentId' => str_repeat(' ', 200) . '1'], 'The comment you are replying to no longer exists.'];
    }

    /**
     * The time that `mb_trim()` needs on PHP 8.2 and 8.3 without PCRE's JIT grows with the square
     * of the spaces, so it must not see more than a field may have.
     *
     * @param array<string, string> $input
     */
    #[DataProvider('endlessSpaces')]
    public function testLengthIsLimitedBeforeSpacesAreTrimmed(array $input, string $error): void
    {
        $app = new TestApp(self::UNSIGNED);
        $app->comment('Hello');

        $response = $app->api()->create('demo', $app->post('/x', $input + ['body' => 'Hi', 'authorName' => 'Jo']));

        self::assertSame(422, $response->getStatusCode());
        self::assertSame(['error' => $error], json_decode((string) $response->getContent(), true));
        self::assertSame(1, $this->storedComments($app));
    }

    public function testSpacesAroundTheInputAreTrimmed(): void
    {
        $app = new TestApp(self::UNSIGNED + ['max_length' => 10]);
        $parent = $app->comment('Hello');

        $response = $app->api()->create('demo', $app->post('/x', [
            'body' => "\n Hi\n\u{00A0}",
            'authorName' => "  Jo\u{3000}",
            'parentId' => ' ' . $parent->getId() . ' ',
            'website' => "\u{00A0} ",
        ]));

        self::assertSame(201, $response->getStatusCode());
        self::assertSame(
            [['body' => 'Hi', 'authorName' => 'Jo', 'parent_id' => $parent->getId()]],
            $app->em->getConnection()->fetchAllAssociative('SELECT body, authorName, parent_id FROM bolt_discussion_comment WHERE id > 1')
        );
    }

    public function testStoredCommentThatIsNotUtf8DoesNotBreakThePageOrTheApi(): void
    {
        $app = new TestApp(self::UNSIGNED);
        // A row written before such input was refused.
        $app->comment("Hello \xC3 there", author: "Jo\xFF");
        $app->em->clear();
        $app->enter(Request::create('/'));

        $html = $app->get(DiscussionExtension::class)->render($app->twig, 'demo');
        self::assertStringContainsString('there', $html);

        $list = $app->api()->list('demo', $app->enter(Request::create('/discussion/api/demo')));
        self::assertSame(200, $list->getStatusCode());
        self::assertStringContainsString('there', (string) $list->getContent());
    }

    public function testInventedReferenceIsRefusedByDefault(): void
    {
        $app = new TestApp();
        $app->comment('Secret of a draft page', 'record-12');

        $create = $app->api()->create('made-up', $app->post('/discussion/api/made-up', ['body' => 'Hi', 'authorName' => 'Jo']));
        self::assertSame(404, $create->getStatusCode());
        self::assertSame(1, $this->storedComments($app));

        foreach (['', '?since=0', '?sig=' . str_repeat('0', 32)] as $query) {
            $list = $app->api()->list('record-12', $app->enter(Request::create('/discussion/api/record-12' . $query)));
            self::assertSame(404, $list->getStatusCode(), $query);
            self::assertStringNotContainsString('Secret', (string) $list->getContent());
        }
    }

    public function testListUrlOfARenderedDiscussionIsAccepted(): void
    {
        $app = new TestApp();
        $app->comment('Hello');
        $url = $this->listUrl($app, 'demo');

        self::assertSame(200, $app->api()->list('demo', $app->enter(Request::create($url)))->getStatusCode());
        self::assertSame(201, $app->api()->create('demo', $app->post($url, ['body' => 'Hi', 'authorName' => 'Jo']))->getStatusCode());
        // The signature is for this reference only.
        self::assertSame(404, $app->api()->list('other', $app->enter(Request::create($url)))->getStatusCode());
    }

    public function testClosedDiscussionIsReadableButRefusesNewComments(): void
    {
        $app = new TestApp();
        $app->comment('Hello');
        $url = $this->listUrl($app, 'demo', ['closed' => true]);

        self::assertSame(200, $app->api()->list('demo', $app->enter(Request::create($url)))->getStatusCode());
        $create = $app->api()->create('demo', $app->post($url, ['body' => 'Hi', 'authorName' => 'Jo']));
        self::assertSame(403, $create->getStatusCode());
        self::assertSame(1, $this->storedComments($app));
    }

    public function testClosedDiscussionShowsNoForms(): void
    {
        $app = new TestApp();
        $app->comment('Hello');
        $app->enter(Request::create('/'));

        $html = $app->get(DiscussionExtension::class)->render($app->twig, 'demo', ['closed' => true]);

        self::assertStringContainsString('Hello', $html);
        self::assertStringContainsString('Comments are closed.', $html);
        self::assertStringNotContainsString('data-bd-composer', $html);
        self::assertStringNotContainsString('data-bd-reply=', $html);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function sameConnection(): iterable
    {
        yield 'one IPv4 address' => ['203.0.113.5', '203.0.113.5'];
        yield 'two addresses of one IPv6 /64' => ['2001:db8:1:2::1', '2001:db8:1:2:ffff::9'];
        yield 'IPv4 written as IPv6' => ['203.0.113.5', '::ffff:203.0.113.5'];
    }

    #[DataProvider('sameConnection')]
    public function testSecondCommentWithinTheLimitGets429(string $first, string $second): void
    {
        $app = new TestApp(self::UNSIGNED);
        $post = static fn (string $ip): JsonResponse => $app->api()->create('demo', $app->post('/x', ['body' => 'Hi', 'authorName' => 'Jo'], $ip));

        self::assertSame(201, $post($first)->getStatusCode());
        $refused = $post($second);
        self::assertSame(429, $refused->getStatusCode());
        self::assertGreaterThan(0, (int) $refused->headers->get('Retry-After'));
        self::assertLessThanOrEqual(10, (int) $refused->headers->get('Retry-After'));

        self::assertSame(201, $post('2001:db8:1:3::1')->getStatusCode(), 'Another network has its own limit.');
        self::assertSame(201, $post('::ffff:203.0.113.6')->getStatusCode(), 'So has another IPv4 address.');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unreadableAddresses(): iterable
    {
        yield 'nginx on a unix socket' => ['unix:'];
        yield 'none' => [''];
    }

    #[DataProvider('unreadableAddresses')]
    public function testVisitorsWithoutAReadableAddressShareOneLimit(string $address): void
    {
        $app = new TestApp(self::UNSIGNED + ['reaction_rate_limit' => 1]);
        $comment = $app->comment('Hello');
        $post = static fn (): int => $app->api()->create('demo', $app->post('/x', ['body' => 'Hi', 'authorName' => 'Jo'], $address))->getStatusCode();
        $react = static fn (): int => $app->api()->reaction($comment, $app->post('/x', ['emoji' => '👍'], $address))->getStatusCode();

        self::assertSame([201, 429], [$post(), $post()]);
        self::assertSame([200, 429], [$react(), $react()]);
        self::assertStringContainsString('trusted_proxies', $app->logger->records[0] ?? '');
    }

    public function testCommentThatIsNotStoredYetCountsForTheLimit(): void
    {
        $app = new TestApp(self::UNSIGNED);
        $post = static fn (): JsonResponse => $app->api()->create('demo', $app->post('/x', ['body' => 'Hi', 'authorName' => 'Jo']));
        self::assertSame(201, $post()->getStatusCode());
        // What a parallel request sees: the first one has passed the check but has no row yet.
        $app->em->getConnection()->executeStatement('DELETE FROM bolt_discussion_comment');

        self::assertSame(429, $post()->getStatusCode());
    }

    public function testSwitchingAReactionOnAndOffIsLimited(): void
    {
        $app = new TestApp(self::UNSIGNED + ['reaction_rate_limit' => 5]);
        $comment = $app->comment('Hello');
        $cookies = ['bd_visitor' => str_repeat('a', 32)];

        $statuses = [];
        for ($i = 0; $i < 7; ++$i) {
            $statuses[] = $app->api()->reaction($comment, $app->post('/x', ['emoji' => '👍'], cookies: $cookies))->getStatusCode();
        }

        self::assertSame([200, 200, 200, 200, 200, 429, 429], $statuses);
    }

    public function testReactionNeedsTheSignatureOfTheDiscussion(): void
    {
        $app = new TestApp();
        $comment = $app->comment('For members only', 'members');
        $app->comment('Hello');
        $react = static fn (string $url): int => $app->api()->reaction($comment, $app->post($url, ['emoji' => '👍']))->getStatusCode();

        self::assertSame(404, $react('/x'));
        self::assertSame(404, $react($this->attribute($app, 'demo', 'reaction-url-template')), 'The signature of another discussion.');
        self::assertSame(0, $this->storedReactions($app));

        self::assertSame(200, $react($this->attribute($app, 'members', 'reaction-url-template')));
        // Scripts of a theme, and pages from a cache, may only know the URL of the list.
        self::assertSame(200, $react('/x?' . parse_url($this->listUrl($app, 'members'), PHP_URL_QUERY)));
        self::assertSame(200, $react('/x?' . parse_url($this->listUrl($app, 'members', ['closed' => true]), PHP_URL_QUERY)), 'Closed for comments, not for reactions.');
    }

    public function testReactionToAHiddenReplyIsRefused(): void
    {
        foreach ([CommentStatus::Spam, CommentStatus::Pending, CommentStatus::Deleted] as $status) {
            $app = new TestApp();
            $reply = $app->comment('Reply', parent: $app->comment('Root', status: $status));
            $url = $this->listUrl($app, 'demo');
            self::assertStringNotContainsString('Reply', (string) $app->api()->list('demo', $app->enter(Request::create($url)))->getContent());

            $response = $app->api()->reaction($reply, $app->post('/x?' . parse_url($url, PHP_URL_QUERY), ['emoji' => '👍']));

            self::assertSame(404, $response->getStatusCode(), $status->value);
            self::assertSame(0, $this->storedReactions($app));
        }
    }

    public function testIpAddressIsNotStored(): void
    {
        $app = new TestApp(self::UNSIGNED);
        $app->api()->create('demo', $app->post('/x', ['body' => 'Hi', 'authorName' => 'Jo']));
        $comment = $app->comment('Hello');
        $app->api()->reaction($comment, $app->post('/x', ['emoji' => '👍'], cookies: ['bd_visitor' => str_repeat('a', 32)]));

        $connection = $app->em->getConnection();
        self::assertSame([null, null], $connection->fetchFirstColumn('SELECT ip_hash FROM bolt_discussion_comment'));
        self::assertSame([null], $connection->fetchFirstColumn('SELECT ip_hash FROM bolt_discussion_reaction'));
    }

    public function testMaintenanceModeClosesTheApi(): void
    {
        $app = new TestApp(self::UNSIGNED, ['general/maintenance_mode' => true]);
        $comment = $app->comment('Hello');

        $responses = [
            'list' => $app->api()->list('demo', $app->enter(Request::create('/x'))),
            'create' => $app->api()->create('demo', $app->post('/x', ['body' => 'Hi', 'authorName' => 'Jo'])),
            'reaction' => $app->api()->reaction($comment, $app->post('/x', ['emoji' => '👍'])),
        ];
        foreach ($responses as $action => $response) {
            self::assertSame(503, $response->getStatusCode(), $action);
            self::assertStringNotContainsString('Hello', (string) $response->getContent());
        }
        self::assertSame(1, $this->storedComments($app));

        $editor = new TestApp(self::UNSIGNED, ['general/maintenance_mode' => true], granted: ['maintenance-mode']);
        self::assertSame(200, $editor->api()->list('demo', $editor->enter(Request::create('/x')))->getStatusCode());
    }

    /**
     * The URL that the rendered widget calls.
     *
     * @param array<string, mixed> $options
     */
    private function listUrl(TestApp $app, string $reference, array $options = []): string
    {
        return $this->attribute($app, $reference, 'list-url', $options);
    }

    /**
     * A data attribute of the rendered widget.
     *
     * @param array<string, mixed> $options
     */
    private function attribute(TestApp $app, string $reference, string $name, array $options = []): string
    {
        $app->enter(Request::create('/'));
        $html = $app->get(DiscussionExtension::class)->render($app->twig, $reference, $options);
        self::assertSame(1, preg_match('/data-' . $name . '="([^"]+)"/', $html, $match));

        return html_entity_decode($match[1]);
    }

    private function storedReactions(TestApp $app): int
    {
        $count = $app->em->getConnection()->fetchOne('SELECT COUNT(*) FROM bolt_discussion_reaction');

        return is_numeric($count) ? (int) $count : -1;
    }

    private function storedComments(TestApp $app): int
    {
        $count = $app->em->getConnection()->fetchOne('SELECT COUNT(*) FROM bolt_discussion_comment');

        return is_numeric($count) ? (int) $count : -1;
    }
}
