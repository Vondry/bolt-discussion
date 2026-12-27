<?php

declare(strict_types=1);

namespace Bolt\Discussion\Twig;

use Bolt\Discussion\DiscussionReference;
use Bolt\Discussion\EventSubscriber\AssetInjectionSubscriber;
use Bolt\Discussion\EventSubscriber\PersonalPageSubscriber;
use Bolt\Discussion\Repository\DiscussionCommentRepository;
use Bolt\Discussion\Service\CountLabel;
use Bolt\Discussion\Service\DiscussionConfig;
use Bolt\Discussion\Service\DiscussionManager;
use Bolt\Discussion\Service\ReferenceSigner;
use Bolt\Discussion\Service\VisitorTokenProvider;
use DateTimeImmutable;
use DateTimeInterface;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use Stringable;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

class DiscussionExtension extends AbstractExtension
{
    private const CSRF_ID = 'bolt_discussion';
    private const ID_PLACEHOLDER = '__ID__';
    private const DOMAIN = 'bolt_discussion';

    /**
     * Shipped mount template, and the theme path that overrides it.
     */
    private const TEMPLATE = '@bolt-discussion/mount.html.twig';

    private const TEMPLATE_OVERRIDE = 'bolt-discussion/mount.html.twig';

    /**
     * discussion() option => label id it overrides, so a single discussion can
     * carry its own composer copy.
     */
    private const LABEL_OPTIONS = [
        'namePlaceholder' => 'name',
        'commentPlaceholder' => 'commentPlaceholder',
        'replyPlaceholder' => 'replyPlaceholder',
        'submitLabel' => 'post',
    ];

    public function __construct(
        private readonly DiscussionConfig $config,
        private readonly DiscussionManager $manager,
        private readonly VisitorTokenProvider $visitor,
        private readonly DiscussionCommentRepository $comments,
        private readonly UrlGeneratorInterface $urlGenerator,
        private readonly CsrfTokenManagerInterface $csrfTokenManager,
        private readonly TranslatorInterface $translator,
        private readonly CountLabel $countLabel,
        private readonly ReferenceSigner $signer,
        private readonly RequestStack $requestStack,
        private readonly LoggerInterface $logger,
        #[Autowire(param: 'kernel.debug')]
        private readonly bool $debug,
    ) {
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('discussion', $this->render(...), ['is_safe' => ['html'], 'needs_environment' => true]),
            new TwigFunction('discussion_count', $this->count(...)),
        ];
    }

    /**
     * Render the discussion mount point. The frontend JS hydrates it.
     *
     * @param array<string, mixed> $options
     */
    public function render(Environment $twig, string|Stringable $reference, array $options = []): string
    {
        $reference = (string) $reference;
        if (! $this->accepts($reference)) {
            return '';
        }

        $closed = (bool) ($options['closed'] ?? false);
        $canModerate = $this->visitor->isModerator();
        $isLoggedIn = $this->visitor->getUser() !== null;
        $signature = $this->signer->sign($reference, $closed);
        $initialPage = $this->manager->getPage($reference, null, null, $canModerate);
        $initialPage['canModerate'] = $canModerate;

        $context = [
            'reference' => $reference,
            'title' => $options['title'] ?? null,
            'closed' => $closed,
            'pollInterval' => $this->config->pollInterval(),
            'reactionsEnabled' => $this->config->reactionsEnabled(),
            'reactions' => $this->config->reactions(),
            'repliesEnabled' => $this->config->repliesEnabled() && ! $closed,
            'requireName' => $this->config->requireName(),
            'maxLength' => $this->config->maxLength(),
            'canModerate' => $canModerate,
            'isLoggedIn' => $isLoggedIn,
            // A token starts a session, and then no cache may share the page. For an anonymous
            // visitor the script fetches one before the first change instead.
            'csrfToken' => $isLoggedIn
                ? $this->csrfTokenManager->getToken(self::CSRF_ID)->getValue()
                : '',
            'csrfTokenUrl' => $this->urlGenerator->generate('bolt_discussion_api_csrf_token'),
            // Signed, so the API only serves discussions that a template prints. Part of the
            // URL, so a theme's own template passes it on without a change.
            'listUrl' => $this->urlGenerator->generate('bolt_discussion_api_list', [
                'reference' => $reference,
                ReferenceSigner::PARAMETER => $signature,
            ]),
            // Routes require a numeric id, so generate with 0 and swap in the
            // client-side placeholder. The "/comment/0" segment is unambiguous.
            'reactionUrlTemplate' => str_replace(
                '/comment/0/',
                '/comment/' . self::ID_PLACEHOLDER . '/',
                $this->urlGenerator->generate('bolt_discussion_api_reaction', [
                    'id' => 0,
                    ReferenceSigner::PARAMETER => $signature,
                ])
            ),
            'deleteUrlTemplate' => str_replace(
                '/comment/0',
                '/comment/' . self::ID_PLACEHOLDER,
                $this->urlGenerator->generate('bolt_discussion_api_delete', ['id' => 0])
            ),
            'locale' => $this->countLabel->locale(),
            'labels' => $this->jsLabels($options),
            'initialPage' => $initialPage,
            'initialJson' => json_encode(
                $initialPage,
                JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR
            ),
            'initialThreads' => $this->initialThreads($initialPage['comments']),
        ];

        $attributes = $this->requestStack->getMainRequest()?->attributes;
        // Tells AssetInjectionSubscriber to add the CSS and JavaScript.
        $attributes?->set(AssetInjectionSubscriber::RENDERED, true);
        if ($isLoggedIn || $canModerate || $this->hasOwnReactions($initialPage['comments'])) {
            $attributes?->set(PersonalPageSubscriber::PERSONAL, true);
        }

        return $twig->render($this->template($twig), $context);
    }

    /**
     * Whether the page shows what this visitor has picked.
     *
     * @param array<int, array<string, mixed>> $comments
     */
    private function hasOwnReactions(array $comments): bool
    {
        foreach ($comments as $comment) {
            $reactions = $comment['reactions'] ?? [];
            if (is_array($reactions) && in_array(true, array_column($reactions, 'mine'), true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The API's URLs contain the reference. With one that the routes don't match, the widget
     * would look normal, but every request of it would fail.
     */
    private function accepts(string $reference): bool
    {
        if (DiscussionReference::isValid($reference)) {
            return true;
        }

        $message = sprintf('Invalid discussion reference "%s". Use %s.', $reference, DiscussionReference::RULE);
        if ($this->debug) {
            throw new InvalidArgumentException($message);
        }
        $this->logger->error('bolt-discussion: ' . $message);

        return false;
    }

    /**
     * The shipped template, unless the active theme ships its own copy at
     * `bolt-discussion/mount.html.twig`. Bolt prepends the theme directory to
     * Twig's main namespace only, so a theme cannot shadow a template inside
     * the @bolt-discussion namespace; this gives themes an explicit hook.
     */
    private function template(Environment $twig): string
    {
        return $twig->getLoader()->exists(self::TEMPLATE_OVERRIDE)
            ? self::TEMPLATE_OVERRIDE
            : self::TEMPLATE;
    }

    public function count(string|Stringable $reference): int
    {
        $reference = (string) $reference;

        return $this->accepts($reference) ? $this->comments->countPublished($reference) : 0;
    }

    /**
     * Translated labels handed to the frontend JS via a data attribute, keyed by
     * short ids the script understands.
     *
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    private function jsLabels(array $options): array
    {
        $sources = [
            'empty' => 'Be the first to comment.',
            'loadMore' => 'Load more comments',
            'name' => 'Your name',
            'replyPlaceholder' => 'Write a reply…',
            'commentPlaceholder' => 'Join the discussion…',
            'post' => 'Post comment',
            'reply' => 'Reply',
            'delete' => 'Delete',
            'staff' => 'staff',
            'pending' => 'awaiting review',
            'awaitingModeration' => 'Thanks! Your comment is awaiting moderation.',
            'genericError' => 'Something went wrong.',
            'networkError' => 'Network error. Please try again.',
            'confirmDelete' => 'Delete this comment?',
            'hideReplies' => 'Hide replies',
            'addReaction' => 'Add reaction',
            'moreReplies' => 'Show more replies',
            'newComments' => 'New comments: %count%',
            'closed' => 'Comments are closed.',
        ];

        $labels = array_map(fn (string $source): string => $this->translator->trans($source, [], self::DOMAIN), $sources);

        // Per-instance overrides, so each discussion() call can set its own
        // composer copy (already translated by the caller if needed). Falls back
        // to the translated defaults above.
        $overrides = [];
        foreach (self::LABEL_OPTIONS as $option => $label) {
            $value = $this->stringOption($options[$option] ?? null);
            if ($value !== null) {
                $labels[$label] = $value;
                $overrides[$option] = true;
            }
        }

        if (isset($overrides['commentPlaceholder']) && ! isset($overrides['replyPlaceholder'])) {
            $labels['replyPlaceholder'] = $labels['commentPlaceholder'];
        }

        // CLDR plural forms for the collapsed reply count; the JS picks one with
        // Intl.PluralRules for the current locale and substitutes %count%.
        $labels['replyCount'] = $this->countLabel->forms('reply_count');

        return $labels;
    }

    private function stringOption(mixed $value): ?string
    {
        if (! is_string($value) && ! $value instanceof Stringable) {
            return null;
        }

        $value = (string) $value;

        return mb_trim($value) === '' ? null : $value;
    }

    /**
     * Shape the flat API payload into roots with replies for the initial
     * server-rendered HTML. JavaScript consumes the original flat payload.
     *
     * @param array<int, array<string, mixed>> $comments
     * @return array<int, array{
     *     comment: array<string, mixed>,
     *     replies: array<int, array<string, mixed>>,
     *     replyLabel: string
     * }>
     */
    private function initialThreads(array $comments): array
    {
        $roots = [];
        $replies = [];

        foreach ($comments as $comment) {
            $comment = $this->withPresentation($comment);
            $id = $comment['id'] ?? null;
            $parentId = $comment['parentId'] ?? null;
            if (! is_int($id)) {
                continue;
            }

            if (! is_int($parentId)) {
                $roots[$id] = [
                    'comment' => $comment,
                    'replies' => [],
                    'replyLabel' => '',
                ];
            } else {
                $replies[$parentId][] = $comment;
            }
        }

        foreach ($roots as $id => &$thread) {
            $thread['replies'] = $replies[$id] ?? [];
            $total = $thread['comment']['replyCount'] ?? null;
            $thread['replyLabel'] = $this->countLabel->replies(is_int($total) ? $total : count($thread['replies']));
        }
        unset($thread);

        return array_values($roots);
    }

    /**
     * @param array<string, mixed> $comment
     * @return array<string, mixed>
     */
    private function withPresentation(array $comment): array
    {
        $author = is_string($comment['author'] ?? null) ? $comment['author'] : '';
        $parts = preg_split('/\s+/u', mb_trim($author), -1, PREG_SPLIT_NO_EMPTY);
        $parts = $parts !== false ? $parts : [];
        if ($parts === []) {
            $initials = '?';
        } elseif (count($parts) === 1) {
            $initials = mb_strtoupper(mb_substr($parts[0], 0, 2));
        } else {
            $initials = mb_strtoupper(
                mb_substr($parts[0], 0, 1) . mb_substr($parts[array_key_last($parts)], 0, 1)
            );
        }

        $hash = 0;
        $utf16 = mb_convert_encoding($author, 'UTF-16BE', 'UTF-8');
        $codeUnits = unpack('n*', $utf16);
        /** @var array<int, int> $codeUnits */
        $codeUnits = $codeUnits !== false ? $codeUnits : [];
        foreach ($codeUnits as $codeUnit) {
            $hash = (($hash * 31) + $codeUnit) & 0xFFFFFFFF;
        }

        $createdAt = new DateTimeImmutable(is_string($comment['createdAt'] ?? null) ? $comment['createdAt'] : 'now');
        $comment['initials'] = $initials;
        $comment['avatarHue'] = $hash % 360;
        $comment['createdLabel'] = $createdAt->format('Y-m-d H:i');
        $comment['createdTitle'] = $createdAt->format(DateTimeInterface::ATOM);

        // avatarUrl, when present, is passed through from the DiscussionManager serialization.

        return $comment;
    }
}
