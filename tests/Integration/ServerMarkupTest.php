<?php

declare(strict_types=1);

namespace Bolt\Discussion\Tests\Integration;

use Bolt\Discussion\Entity\DiscussionReaction;
use Bolt\Discussion\Tests\Support\TestApp;
use Bolt\Discussion\Twig\DiscussionExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * Keeps tests/js/fixtures/server-markup.html equal to what the template prints, so the widget
 * tests in tests/js take over real markup. After a change of the template, write it again:
 *
 *     UPDATE_FIXTURES=1 vendor/bin/phpunit tests/Integration/ServerMarkupTest.php
 */
class ServerMarkupTest extends TestCase
{
    private const FIXTURE = __DIR__ . '/../js/fixtures/server-markup.html';

    public function testFixtureOfTheWidgetTestsIsCurrent(): void
    {
        $app = new TestApp([
            'reactions' => ['👍', '🎉'],
        ]);
        $root = $app->comment("First line\nSecond line", author: '🦊 Fox');
        $app->comment('A reply', parent: $root, author: 'Žofie');
        foreach (['🎉', '👍', '😂'] as $emoji) {
            $app->save((new DiscussionReaction())->setComment($root)->setEmoji($emoji)->setVisitorToken('anon:x'));
        }
        $app->em->getConnection()->executeStatement("UPDATE bolt_discussion_comment SET created_at = '2026-06-23 10:00:00', updated_at = '2026-06-23 10:00:00'");
        $app->em->clear();
        $app->translator->setLocale('cs');
        $app->enter(Request::create('/'));

        $html = $app->get(DiscussionExtension::class)->render($app->twig, 'demo', ['title' => 'Diskuse']);
        // The time of the request is different in every run.
        $html = preg_replace(['/"serverTime":"[^"]+"/', '/"cursor":"[^"]+"/'], ['"serverTime":"2026-06-23T10:01:00+00:00"', '"cursor":"1782208858.0"'], $html);
        self::assertIsString($html);

        if (getenv('UPDATE_FIXTURES') === '1') {
            file_put_contents(self::FIXTURE, $html);
        }
        self::assertStringEqualsFile(self::FIXTURE, $html, 'Run this test with UPDATE_FIXTURES=1 after changing the template.');
    }
}
