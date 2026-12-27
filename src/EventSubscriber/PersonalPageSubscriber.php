<?php

declare(strict_types=1);

namespace Bolt\Discussion\EventSubscriber;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Keeps a page out of shared caches when its discussion shows something personal: which reactions
 * are the visitor's own, or what only a logged-in user gets. All other pages stay as cacheable as
 * the site has made them.
 */
class PersonalPageSubscriber implements EventSubscriberInterface
{
    /**
     * Request attribute that `discussion()` sets on the main request.
     */
    public const PERSONAL = '_bolt_discussion_personal';

    /**
     * After the listeners of the site, which may make the page public.
     */
    private const PRIORITY = -900;

    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::RESPONSE => ['onResponse', self::PRIORITY],
        ];
    }

    public function onResponse(ResponseEvent $event): void
    {
        if (! $event->isMainRequest() || ! $event->getRequest()->attributes->getBoolean(self::PERSONAL)) {
            return;
        }

        $response = $event->getResponse();
        $response->setPrivate();
        $response->headers->removeCacheControlDirective('s-maxage');
    }
}
