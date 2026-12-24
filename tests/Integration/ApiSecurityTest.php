<?php

declare(strict_types=1);

namespace Bolt\Discussion\Tests\Integration;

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
        $app->enter(Request::create('/'));
        $html = $app->get(DiscussionExtension::class)->render($app->twig, $reference, $options);
        self::assertSame(1, preg_match('/data-list-url="([^"]+)"/', $html, $match));

        return html_entity_decode($match[1]);
    }

    private function storedComments(TestApp $app): int
    {
        $count = $app->em->getConnection()->fetchOne('SELECT COUNT(*) FROM bolt_discussion_comment');

        return is_numeric($count) ? (int) $count : -1;
    }
}
