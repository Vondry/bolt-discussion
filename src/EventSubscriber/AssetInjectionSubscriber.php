<?php

declare(strict_types=1);

namespace Bolt\Discussion\EventSubscriber;

use Bolt\Discussion\Service\BuiltAssets;
use Bolt\Widget\Injector\RequestZone;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Injects the extension's built CSS/JS into pages, but only when a discussion
 * is actually present on the page.
 */
class AssetInjectionSubscriber implements EventSubscriberInterface
{
    /**
     * Request attribute that `discussion()` sets on the main request.
     */
    public const RENDERED = '_bolt_discussion';

    public function __construct(
        private readonly UrlGeneratorInterface $urlGenerator,
        private readonly BuiltAssets $assets,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::RESPONSE => 'onResponse'];
    }

    public function onResponse(ResponseEvent $event): void
    {
        if (! $event->isMainRequest()) {
            return;
        }

        $response = $event->getResponse();
        $content = $response->getContent();
        if (! is_string($content) || ! $this->isHtml($response) || ! $this->hasDiscussion($event->getRequest(), $content)) {
            return;
        }

        $css = sprintf('<link rel="stylesheet" href="%s">', $this->url('discussion.css'));
        $js = sprintf('<script type="module" src="%s"></script>', $this->url('discussion.js'));

        // One tag each: an inline script may contain the closing tags as text.
        $head = mb_stripos($content, '</head>', 0, '8bit');
        $content = $head === false
            ? $css . $content
            : substr_replace($content, $css . "\n", $head, 0);

        $body = mb_strripos($content, '</body>', 0, '8bit');
        $content = $body === false
            ? $content . $js
            : substr_replace($content, $js . "\n", $body, 0);

        $response->setContent($content);
    }

    /**
     * Whether `discussion()` ran in this request, or the page holds one from a cache.
     */
    private function hasDiscussion(Request $request, string $content): bool
    {
        if ($request->attributes->getBoolean(self::RENDERED)) {
            return true;
        }

        return RequestZone::isForFrontend($request)
            && preg_match('/\sclass=(["\'])(?:[^"\']*\s)?bolt-discussion(?:\s[^"\']*)?\1/', $content) === 1;
    }

    /**
     * Symfony fills in a missing content type later, and then it is HTML.
     */
    private function isHtml(Response $response): bool
    {
        $contentType = (string) $response->headers->get('Content-Type', 'text/html');

        return str_starts_with($contentType, 'text/html') || str_starts_with($contentType, 'application/xhtml+xml');
    }

    private function url(string $file): string
    {
        $version = $this->assets->version($file);
        $parameters = [
            'file' => $file,
        ] + ($version === null ? [] : [
            'v' => $version,
        ]);

        return htmlspecialchars($this->urlGenerator->generate('bolt_discussion_asset', $parameters), ENT_QUOTES);
    }
}
