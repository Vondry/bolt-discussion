<?php

declare(strict_types=1);

namespace Bolt\Discussion\Controller\Api;

use Bolt\Configuration\Config;
use Bolt\Discussion\DiscussionReference;
use Bolt\Discussion\Entity\DiscussionComment;
use Bolt\Discussion\Enum\CommentStatus;
use Bolt\Discussion\Exception\RateLimitException;
use Bolt\Discussion\Exception\ValidationException;
use Bolt\Discussion\PollCursor;
use Bolt\Discussion\Service\DiscussionConfig;
use Bolt\Discussion\Service\DiscussionManager;
use Bolt\Discussion\Service\ReferenceSigner;
use Bolt\Discussion\Service\VisitorTokenProvider;
use Bolt\Extension\ExtensionController;
use Stringable;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The public JSON API of the widget.
 *
 * Not in Bolt's frontend zone, whose widgets and locale handling are meant for pages. Bolt
 * applies the maintenance mode by that zone, so the actions check it themselves.
 */
#[Route('/discussion/api')]
class DiscussionApiController extends ExtensionController
{
    private const CSRF_ID = 'bolt_discussion';
    private const DOMAIN = 'bolt_discussion';
    private const SYNC_POLL_LIMIT = 100;

    /**
     * The URLs have no language, so the widget names the one of its page.
     */
    private const LOCALE_HEADER = 'X-BD-Locale';

    /**
     * @param string $locales the languages of the site, separated by `|`
     */
    public function __construct(
        Config $config,
        private readonly DiscussionManager $manager,
        private readonly VisitorTokenProvider $visitor,
        private readonly CsrfTokenManagerInterface $csrfTokenManager,
        private readonly TranslatorInterface $translator,
        private readonly DiscussionConfig $discussionConfig,
        private readonly ReferenceSigner $signer,
        #[Autowire(param: 'app_locales')]
        private readonly string $locales,
    ) {
        parent::__construct($config);
    }

    #[Route('/csrf/token', name: 'bolt_discussion_api_csrf_token', methods: ['GET'])]
    public function csrfToken(Request $request): JsonResponse
    {
        if ($this->isClosedForMaintenance()) {
            return $this->maintenance($request);
        }

        $response = new JsonResponse([
            'token' => $this->csrfTokenManager->getToken(self::CSRF_ID)->getValue(),
        ]);
        $response->setPrivate();
        $response->setMaxAge(0);
        $response->headers->addCacheControlDirective('no-store');

        return $this->finish($response);
    }

    #[Route('/{reference}', name: 'bolt_discussion_api_list', methods: ['GET'], requirements: ['reference' => DiscussionReference::PATTERN])]
    public function list(string $reference, Request $request): JsonResponse
    {
        if ($this->isClosedForMaintenance()) {
            return $this->maintenance($request);
        }
        if ($this->isOpen($reference, $request) === null) {
            return $this->error($request, 'Invalid discussion reference.', Response::HTTP_NOT_FOUND);
        }

        $canModerate = $this->visitor->isModerator();
        $query = $request->query;

        if ($query->has('changes') || $query->has('since')) {
            $syncIds = $this->syncIds($request);
            if ($syncIds === null) {
                return $this->error($request, 'Invalid comment polling request.', Response::HTTP_BAD_REQUEST);
            }

            $payload = $this->poll($reference, $request, $canModerate);
            if ($payload === null) {
                return $this->error($request, 'Invalid polling cursor.', Response::HTTP_BAD_REQUEST);
            }
            if ($syncIds !== []) {
                $payload += $this->manager->getPollUpdates($reference, $syncIds, $canModerate);
            }
        } elseif ($query->has('replies_of')) {
            $rootId = $this->positiveInt($request, 'replies_of');
            $after = $query->has('after') ? $this->positiveInt($request, 'after') : 0;
            if ($rootId === null || $after === null) {
                return $this->error($request, 'Invalid comment request.', Response::HTTP_BAD_REQUEST);
            }
            $payload = $this->manager->getReplies($reference, $rootId, $after, $canModerate);
        } else {
            // Initial / "load more": cursor-paginated page of root comments.
            $before = $query->has('before') ? (int) $query->get('before') : null;
            $perPage = $query->has('per_page') ? (int) $query->get('per_page') : null;
            $payload = $this->manager->getPage($reference, $before, $perPage, $canModerate);
        }

        $payload['canModerate'] = $canModerate;

        return $this->finish(new JsonResponse($payload));
    }

    #[Route('/{reference}', name: 'bolt_discussion_api_create', methods: ['POST'], requirements: ['reference' => DiscussionReference::PATTERN])]
    public function create(string $reference, Request $request): JsonResponse
    {
        if ($this->isClosedForMaintenance()) {
            return $this->maintenance($request);
        }

        $isOpen = $this->isOpen($reference, $request);
        if ($isOpen === null) {
            return $this->error($request, 'Invalid discussion reference.', Response::HTTP_NOT_FOUND);
        }
        if (! $isOpen) {
            return $this->error($request, 'Comments are closed.', Response::HTTP_FORBIDDEN);
        }

        $input = $this->input($request);

        if (! $this->isCsrfTokenValid(self::CSRF_ID, $this->stringInput($input['_token'] ?? null))) {
            return $this->invalidCsrf($request, 'Invalid security token. Please reload the page.');
        }

        try {
            $result = $this->manager->createComment($reference, $input, $request);
        } catch (ValidationException $e) {
            return $this->refused($request, $e);
        }

        return $this->finish(new JsonResponse($result, Response::HTTP_CREATED));
    }

    #[Route('/comment/{id}', name: 'bolt_discussion_api_delete', methods: ['DELETE'], requirements: ['id' => '\d+'])]
    public function delete(DiscussionComment $comment, Request $request): JsonResponse
    {
        if (! $this->visitor->isModerator()) {
            return $this->error($request, 'Not authorised.', Response::HTTP_FORBIDDEN);
        }
        if (! $this->isCsrfTokenValid(self::CSRF_ID, (string) $request->headers->get('X-CSRF-Token', ''))) {
            return $this->invalidCsrf($request, 'Invalid security token.');
        }

        // Doctrine clears the id of a removed entity.
        $id = $comment->getId();
        $this->manager->deleteComment($comment);

        return $this->finish(new JsonResponse([
            'status' => 'deleted',
            'id' => $id,
        ]));
    }

    #[Route('/comment/{id}/reaction', name: 'bolt_discussion_api_reaction', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function reaction(DiscussionComment $comment, Request $request): JsonResponse
    {
        if ($this->isClosedForMaintenance()) {
            return $this->maintenance($request);
        }
        if (! $this->isShown($comment) || $this->isOpen($comment->getReference(), $request) === null) {
            return $this->error($request, 'Comment not available.', Response::HTTP_NOT_FOUND);
        }

        $input = $this->input($request);
        if (! $this->isCsrfTokenValid(self::CSRF_ID, $this->stringInput($input['_token'] ?? null))) {
            return $this->invalidCsrf($request, 'Invalid security token.');
        }

        try {
            $result = $this->manager->toggleReaction($comment, $this->stringInput($input['emoji'] ?? null), $request);
        } catch (ValidationException $e) {
            return $this->refused($request, $e);
        }

        return $this->finish(new JsonResponse($result));
    }

    /**
     * Whether new comments are accepted for this reference, or null when the request does not
     * come from a discussion that a template has printed.
     */
    private function isOpen(string $reference, Request $request): ?bool
    {
        $signature = $request->query->all()[ReferenceSigner::PARAMETER] ?? null;
        $isOpen = is_string($signature) ? $this->signer->isOpen($reference, $signature) : null;

        return $isOpen ?? ($this->discussionConfig->requireSignedReference() ? null : true);
    }

    /**
     * Whether everybody can see the comment. A reply is shown only below its root.
     */
    private function isShown(DiscussionComment $comment): bool
    {
        $root = $comment->getParent();

        return $comment->getStatus() === CommentStatus::Published
            && ($root === null || $root->getStatus() === CommentStatus::Published);
    }

    private function isClosedForMaintenance(): bool
    {
        return (bool) $this->boltConfig->get('general/maintenance_mode') && ! $this->isGranted('maintenance-mode');
    }

    /**
     * Incremental fetch: by the cursor of the last answer, or by the highest known id for
     * scripts from before 2.2. Null when the cursor is invalid.
     *
     * @return array<string, mixed>|null
     */
    private function poll(string $reference, Request $request, bool $canModerate): ?array
    {
        if ($request->query->has('changes')) {
            $cursor = $request->query->all()['changes'];
            $cursor = is_string($cursor) ? PollCursor::parse($cursor) : null;

            return $cursor === null ? null : $this->manager->getChanges($reference, $cursor, $canModerate);
        }

        $since = $this->positiveInt($request, 'since');

        return $since === null ? null : $this->manager->getThread($reference, $since, $canModerate);
    }

    /**
     * A query parameter that is an integer from 0, or null.
     */
    private function positiveInt(Request $request, string $name): ?int
    {
        $value = filter_var($request->query->all()[$name] ?? null, FILTER_VALIDATE_INT, [
            'options' => [
                'min_range' => 0,
            ],
        ]);

        return $value === false ? null : $value;
    }

    /**
     * @param array<string, string|int> $params
     */
    private function error(Request $request, string $message, int $status, array $params = []): JsonResponse
    {
        return $this->finish(new JsonResponse([
            'error' => $this->t($request, $message, $params),
        ], $status));
    }

    private function refused(Request $request, ValidationException $exception): JsonResponse
    {
        if (! $exception instanceof RateLimitException) {
            return $this->error($request, $exception->getMessage(), Response::HTTP_UNPROCESSABLE_ENTITY, $exception->getParameters());
        }

        $response = $this->error($request, $exception->getMessage(), Response::HTTP_TOO_MANY_REQUESTS, $exception->getParameters());
        $response->headers->set('Retry-After', (string) $exception->getRetryAfter());

        return $response;
    }

    private function maintenance(Request $request): JsonResponse
    {
        return $this->error($request, 'The site is under maintenance. Please try again later.', Response::HTTP_SERVICE_UNAVAILABLE);
    }

    private function invalidCsrf(Request $request, string $message): JsonResponse
    {
        return $this->finish(new JsonResponse([
            'error' => $this->t($request, $message),
            'code' => 'invalid_csrf',
        ], Response::HTTP_BAD_REQUEST));
    }

    /**
     * @param array<string, string|int> $params
     */
    private function t(Request $request, string $message, array $params = []): string
    {
        $locale = $request->headers->get(self::LOCALE_HEADER);
        $locale = in_array($locale, explode('|', $this->locales), true) ? $locale : null;

        return $this->translator->trans($message, $params, self::DOMAIN, $locale);
    }

    /**
     * Read input from either a JSON body or a classic form post.
     *
     * @return array<string, mixed>
     */
    private function input(Request $request): array
    {
        if (str_contains((string) $request->headers->get('Content-Type'), 'application/json')) {
            $decoded = json_decode((string) $request->getContent(), true);

            return is_array($decoded) ? array_filter($decoded, is_string(...), ARRAY_FILTER_USE_KEY) : [];
        }

        return $request->request->all();
    }

    private function stringInput(mixed $value): string
    {
        if ($value === null) {
            return '';
        }

        if (is_bool($value)) {
            return $value ? '1' : '';
        }

        if (is_scalar($value) || $value instanceof Stringable) {
            return (string) $value;
        }

        return '';
    }

    /**
     * Parse the bounded list of already-loaded comments whose visibility and
     * reaction aggregates should be refreshed as part of the normal poll.
     *
     * @return int[]|null
     */
    private function syncIds(Request $request): ?array
    {
        if (! $request->query->has('sync_ids')) {
            return [];
        }

        $raw = $request->query->all()['sync_ids'];
        if (! is_string($raw) || $raw === '') {
            return null;
        }

        $ids = [];
        foreach (explode(',', $raw) as $value) {
            if (! ctype_digit($value) || (int) $value < 1) {
                return null;
            }
            $ids[(int) $value] = (int) $value;
            if (count($ids) > self::SYNC_POLL_LIMIT) {
                return null;
            }
        }

        return array_values($ids);
    }

    /**
     * Attach a freshly-issued visitor cookie (if any) before returning.
     */
    private function finish(JsonResponse $response): JsonResponse
    {
        $this->visitor->applyCookie($response);

        return $response;
    }
}
