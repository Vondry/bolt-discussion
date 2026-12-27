<?php

declare(strict_types=1);

namespace Bolt\Discussion\Tests\Integration;

use Bolt\Discussion\Controller\AssetController;
use Bolt\Discussion\Entity\DiscussionReaction;
use Bolt\Discussion\EventSubscriber\AssetInjectionSubscriber;
use Bolt\Discussion\Service\DiscussionConfig;
use Bolt\Discussion\Service\VisitorTokenProvider;
use Bolt\Discussion\Tests\Support\TestApp;
use Bolt\Discussion\Twig\DiscussionExtension;
use Bolt\Widget\Injector\RequestZone;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * A discussion in a page of the site: the Twig functions, the injected assets, and state that
 * must not outlive a request.
 */
class PageTest extends TestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidReferences(): iterable
    {
        yield 'accent' => ['článek-1'];
        yield 'slash' => ['blog/42'];
        yield 'space' => ['my page'];
        yield 'empty' => [''];
        yield 'too long' => [str_repeat('a', 192)];
    }

    #[DataProvider('invalidReferences')]
    public function testReferenceTheApiCannotServeIsReportedToTheDeveloper(string $reference): void
    {
        $app = new TestApp(debug: true, strictRequirements: true);
        $app->enter(Request::create('/'));
        $extension = $app->get(DiscussionExtension::class);

        foreach ([
            fn () => $extension->render($app->twig, $reference),
            fn () => $extension->count($reference),
        ] as $call) {
            try {
                $call();
                self::fail('Expected an exception.');
            } catch (InvalidArgumentException $exception) {
                self::assertStringContainsString('letters without accents', $exception->getMessage());
            }
        }
    }

    #[DataProvider('invalidReferences')]
    public function testReferenceTheApiCannotServePrintsNoDeadWidgetInProduction(string $reference): void
    {
        $app = new TestApp(debug: false);
        $app->enter(Request::create('/'));
        $extension = $app->get(DiscussionExtension::class);

        self::assertSame('', $extension->render($app->twig, $reference));
        self::assertSame(0, $extension->count($reference));
        self::assertCount(2, $app->logger->records);
        self::assertStringStartsWith('error: ', $app->logger->records[0] ?? '');
    }

    public function testLongestReferenceWorks(): void
    {
        $app = new TestApp();
        $app->enter(Request::create('/'));

        self::assertStringContainsString('class="bolt-discussion"', $app->get(DiscussionExtension::class)->render($app->twig, str_repeat('a', 191)));
    }

    public function testAssetsAreAddedWhateverTheThemeDoesToTheRootElement(): void
    {
        $app = new TestApp();
        $content = $this->inject($app, '<html><head></head><body><div id="c" class="my-theme"></div></body></html>', rendered: true);
        self::assertSame(1, mb_substr_count($content, 'discussion.css'));
        self::assertSame(1, mb_substr_count($content, 'discussion.js'));

        // HTML from a cache: nothing was rendered in this request.
        foreach (['class="bolt-discussion my-theme"', 'class="my-theme bolt-discussion"', "class='bolt-discussion'"] as $class) {
            $content = $this->inject($app, '<html><head></head><body><div ' . $class . '></div></body></html>');
            self::assertSame(1, mb_substr_count($content, 'discussion.js'), $class);
        }
        self::assertStringNotContainsString('discussion.js', $this->inject($app, '<html><head></head><body><p class="bolt-discussion__empty">x</p></body></html>'));
    }

    public function testClosingTagsInsideAScriptAreLeftAlone(): void
    {
        $script = '<script>const page = "<head></head><body></body>";</script>';
        $content = $this->inject(new TestApp(), '<html><head><title>x</title></head><body><div class="bolt-discussion"></div>' . $script . '</body></html>');

        self::assertSame(1, mb_substr_count($content, '<link rel="stylesheet"'));
        self::assertSame(1, mb_substr_count($content, '<script type="module"'));
        self::assertStringContainsString($script, $content);
        self::assertMatchesRegularExpression('~<title>x</title><link [^>]+>\s*</head>~', $content);
        self::assertMatchesRegularExpression('~<script type="module" [^>]+></script>\s*</body></html>$~', $content);
    }

    public function testOtherContentTypesAreLeftAlone(): void
    {
        $json = '{"html":"<div class=\"bolt-discussion\"></div>"}';
        self::assertSame($json, $this->inject(new TestApp(), $json, 'application/json', rendered: true));
    }

    public function testAssetUrlsChangeWithTheFile(): void
    {
        $content = $this->inject(new TestApp(), '<html><head></head><body><div class="bolt-discussion"></div></body></html>');

        foreach (['discussion.css', 'discussion.js'] as $file) {
            self::assertSame(1, preg_match('~/discussion/asset/' . preg_quote($file, '~') . '\?v=([0-9a-f]{8,})"~', $content, $match), $content);
            $hash = hash_file('xxh128', \dirname(__DIR__, 2) . '/public/build/' . $file);
            self::assertStringStartsWith($match[1], (string) $hash);
        }
    }

    public function testUnchangedAssetIsNotSentAgain(): void
    {
        $controller = (new TestApp())->get(AssetController::class);
        $first = $controller->serve('discussion.js', Request::create('/x'));
        self::assertSame(200, $first->getStatusCode());
        self::assertLessThanOrEqual(3600, $first->getMaxAge());

        foreach (['If-None-Match' => 'ETag', 'If-Modified-Since' => 'Last-Modified'] as $condition => $validator) {
            self::assertNotNull($first->headers->get($validator), $validator);
            $request = Request::create('/x');
            $request->headers->set($condition, (string) $first->headers->get($validator));
            self::assertSame(304, $controller->serve('discussion.js', $request)->getStatusCode(), $condition);
        }

        $version = mb_substr((string) hash_file('xxh128', \dirname(__DIR__, 2) . '/public/build/discussion.js'), 0, 12);
        $versioned = $controller->serve('discussion.js', Request::create('/x?v=' . $version));
        self::assertSame(31536000, $versioned->getMaxAge());
        self::assertStringContainsString('immutable', (string) $versioned->headers->get('Cache-Control'));
        // A page from before or after a deploy must not pin the wrong file.
        self::assertLessThanOrEqual(3600, $controller->serve('discussion.js', Request::create('/x?v=0123456789ab'))->getMaxAge());
    }

    public function testVisitorIsForgottenBetweenTheRequestsOfAWorker(): void
    {
        $app = new TestApp();
        $visitor = $app->get(VisitorTokenProvider::class);
        $app->enter(Request::create('/', cookies: ['bd_visitor' => str_repeat('a', 32)]));
        self::assertSame('anon:' . str_repeat('a', 32), $visitor->getToken());
        $this->resetServices($app);

        $app->enter(Request::create('/'));
        $issued = $visitor->getToken();
        self::assertNotSame('anon:' . str_repeat('a', 32), $issued);
        $this->resetServices($app);

        $app->enter(Request::create('/', cookies: ['bd_visitor' => str_repeat('b', 32)]));
        self::assertSame('anon:' . str_repeat('b', 32), $visitor->getToken());
        $response = new Response();
        $visitor->applyCookie($response);
        self::assertSame([], $response->headers->getCookies());
    }

    public function testPageWithSomethingPersonalIsNotForSharedCaches(): void
    {
        $visitor = ['bd_visitor' => str_repeat('a', 32)];
        $app = new TestApp();
        $comment = $app->comment('Hello');
        $app->comment('Elsewhere', 'other');
        $app->save((new DiscussionReaction())->setComment($comment)->setEmoji('👍')->setVisitorToken('anon:' . $visitor['bd_visitor']));

        $own = $this->cacheControl($app, 'demo', $visitor);
        self::assertStringContainsString('private', $own, 'The page shows which reactions are of this visitor.');
        self::assertStringNotContainsString('public', $own);
        self::assertStringNotContainsString('s-maxage', $own);

        // Everything else stays cacheable.
        foreach ([
            'nobody known' => $this->cacheControl($app, 'demo', []),
            'somebody else' => $this->cacheControl($app, 'demo', ['bd_visitor' => str_repeat('b', 32)]),
            'a page without own reactions' => $this->cacheControl($app, 'other', $visitor),
        ] as $who => $cacheControl) {
            self::assertStringContainsString('public', $cacheControl, $who);
            self::assertStringContainsString('s-maxage=600', $cacheControl, $who);
        }

        // Pending comments and a token.
        $member = new TestApp(user: TestApp::user('jane'));
        self::assertStringContainsString('private', $this->cacheControl($member, 'demo', []));
    }

    /**
     * @return iterable<string, array{mixed, int}>
     */
    public static function pollIntervals(): iterable
    {
        yield 'off' => [0, 0];
        yield 'negative' => [-5, 0];
        yield 'far too often' => [100, 2000];
        yield 'shortest' => [2000, 2000];
        yield 'default' => [10000, 10000];
    }

    #[DataProvider('pollIntervals')]
    public function testPollIntervalHasALowerLimit(mixed $configured, int $expected): void
    {
        self::assertSame($expected, (new TestApp(['poll_interval' => $configured]))->get(DiscussionConfig::class)->pollInterval());
    }

    /**
     * Cache-Control of a page with a discussion, on a site that lets shared caches keep its pages.
     *
     * @param array<string, string> $cookies
     */
    private function cacheControl(TestApp $app, string $reference, array $cookies): string
    {
        $app->get(VisitorTokenProvider::class)->reset();
        $request = $app->enter(Request::create('/', cookies: $cookies));
        $response = new Response($app->get(DiscussionExtension::class)->render($app->twig, $reference));
        $response->setPublic();
        $response->setSharedMaxAge(600);

        return (string) $app->respond(self::createStub(HttpKernelInterface::class), $request, $response)->headers->get('Cache-Control');
    }

    private function inject(TestApp $app, string $html, string $contentType = 'text/html; charset=UTF-8', bool $rendered = false): string
    {
        $request = $app->enter(Request::create('/'));
        RequestZone::setToRequest($request, $rendered ? RequestZone::NOWHERE : RequestZone::FRONTEND);
        if ($rendered) {
            $app->get(DiscussionExtension::class)->render($app->twig, 'demo');
        }
        $response = new Response($html, Response::HTTP_OK, [
            'Content-Type' => $contentType,
        ]);
        $app->get(AssetInjectionSubscriber::class)->onResponse(new ResponseEvent(
            self::createStub(HttpKernelInterface::class),
            $request,
            HttpKernelInterface::MAIN_REQUEST,
            $response
        ));

        return (string) $response->getContent();
    }

    /**
     * What Symfony does between two requests of one process.
     */
    private function resetServices(TestApp $app): void
    {
        foreach ([VisitorTokenProvider::class, DiscussionConfig::class] as $class) {
            $service = $app->get($class);
            if ($service instanceof ResetInterface) {
                $service->reset();
            }
        }
    }
}
