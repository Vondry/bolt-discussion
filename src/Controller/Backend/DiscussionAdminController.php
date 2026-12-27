<?php

declare(strict_types=1);

namespace Bolt\Discussion\Controller\Backend;

use Bolt\Controller\Backend\BackendZoneInterface;
use Bolt\Discussion\DiscussionReference;
use Bolt\Discussion\Entity\DiscussionComment;
use Bolt\Discussion\Enum\CommentStatus;
use Bolt\Discussion\Repository\DiscussionCommentRepository;
use Bolt\Discussion\Repository\DiscussionReactionRepository;
use Bolt\Discussion\Service\CountLabel;
use Bolt\Discussion\Service\DiscussionManager;
use Closure;
use Pagerfanta\Adapter\CallbackAdapter;
use Pagerfanta\Pagerfanta;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

#[IsGranted('ROLE_EDITOR')]
#[Route('/extension/discussion')]
class DiscussionAdminController extends AbstractController implements BackendZoneInterface
{
    private const CSRF_ID = 'bolt_discussion_admin';
    private const DOMAIN = 'bolt_discussion';
    private const DISCUSSIONS_PER_PAGE = 50;
    private const THREADS_PER_PAGE = 25;
    private const PENDING_PER_PAGE = 50;
    private const REPLIES_PER_THREAD = 20;
    private const REPLIES_PER_PAGE = 50;

    public function __construct(
        private readonly DiscussionManager $manager,
        private readonly DiscussionCommentRepository $comments,
        private readonly DiscussionReactionRepository $reactions,
        private readonly TranslatorInterface $translator,
        private readonly CountLabel $countLabel,
    ) {
    }

    #[Route('', name: 'bolt_discussion_admin', methods: ['GET'])]
    public function index(Request $request): Response
    {
        return $this->render('@bolt-discussion/backend/index.html.twig', [
            'discussions' => $this->page(
                $request,
                self::DISCUSSIONS_PER_PAGE,
                $this->comments->countReferences(...),
                $this->comments->findReferencesOverview(...)
            ),
            'pending' => $this->comments->countPending(),
        ]);
    }

    /**
     * The comments of all discussions that wait for approval.
     */
    #[Route('/pending', name: 'bolt_discussion_admin_pending', methods: ['GET'])]
    public function pending(Request $request): Response
    {
        $comments = $this->page(
            $request,
            self::PENDING_PER_PAGE,
            $this->comments->countPending(...),
            $this->comments->findPending(...)
        );

        return $this->render('@bolt-discussion/backend/pending.html.twig', [
            'comments' => $comments,
            'accounts' => $this->accounts([...$comments->getCurrentPageResults()]),
        ]);
    }

    /**
     * All replies of one comment, the newest first. The thread shows only the latest ones.
     */
    #[Route('/comment/{id}/replies', name: 'bolt_discussion_admin_replies', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function replies(DiscussionComment $comment, Request $request): Response
    {
        if ($comment->getStatus() === CommentStatus::Deleted) {
            throw $this->createNotFoundException();
        }

        $id = (int) $comment->getId();
        $replies = $this->page(
            $request,
            self::REPLIES_PER_PAGE,
            fn (): int => $this->comments->countRepliesForAdmin([$id])[$id] ?? 0,
            fn (int $offset, int $length): array => $this->comments->findRepliesPageForAdmin($id, $offset, $length)
        );
        /** @var list<DiscussionComment> $comments */
        $comments = [$comment, ...$replies->getCurrentPageResults()];

        return $this->render('@bolt-discussion/backend/replies.html.twig', [
            'reference' => $comment->getReference(),
            'comment' => $comment,
            'replies' => $replies,
            'replyLabel' => $this->countLabel->replies($replies->getNbResults()),
            'accounts' => $this->accounts($comments),
            'reactions' => $this->reactions->summaryFor($this->ids($comments), ''),
        ]);
    }

    #[Route('/view/{reference}', name: 'bolt_discussion_admin_thread', methods: ['GET'], requirements: ['reference' => DiscussionReference::PATTERN])]
    public function thread(string $reference, Request $request): Response
    {
        $roots = $this->page(
            $request,
            self::THREADS_PER_PAGE,
            fn (): int => $this->comments->countRootsForAdmin($reference),
            fn (int $offset, int $length): array => $this->comments->findRootsForAdmin($reference, $offset, $length)
        );
        /** @var list<DiscussionComment> $comments */
        $comments = [...$roots->getCurrentPageResults()];
        $rootIds = $this->ids($comments);
        $comments = [...$comments, ...$this->comments->findRepliesForAdmin($rootIds, self::REPLIES_PER_THREAD)];

        return $this->render('@bolt-discussion/backend/thread.html.twig', [
            'reference' => $reference,
            'comments' => $comments,
            'commentCountLabel' => $this->countLabel->comments($this->comments->countForAdmin($reference)),
            'threads' => $this->buildThreads($comments, $this->comments->countRepliesForAdmin($rootIds)),
            'accounts' => $this->accounts($comments),
            'pages' => $roots,
            'reactions' => $this->reactions->summaryFor($this->ids($comments), ''),
        ]);
    }

    /**
     * @template T
     * @param Closure(): int $count
     * @param Closure(int, int): iterable<array-key, T> $slice gets the offset and the length
     * @return Pagerfanta<T> on the requested page, or on the nearest one that exists
     */
    private function page(Request $request, int $perPage, Closure $count, Closure $slice): Pagerfanta
    {
        /** @var CallbackAdapter<T> $adapter */
        $adapter = new CallbackAdapter(static fn (): int => max(0, $count()), $slice);
        $pager = new Pagerfanta($adapter);
        $pager->setNormalizeOutOfRangePages(true);
        $pager->setMaxPerPage(max(1, $perPage));
        $pager->setCurrentPage(max(1, (int) $request->query->get('page', '1')));

        return $pager;
    }

    /**
     * @param DiscussionComment[] $comments
     * @return list<int>
     */
    private function ids(array $comments): array
    {
        return array_values(array_map(static fn (DiscussionComment $comment): int => (int) $comment->getId(), $comments));
    }

    /**
     * The user names of the accounts that wrote the comments.
     *
     * @param DiscussionComment[] $comments
     * @return array<int, string> by user id
     */
    private function accounts(array $comments): array
    {
        $ids = [];
        foreach ($comments as $comment) {
            $id = (int) $comment->getAuthor()?->getId();
            if ($id > 0) {
                $ids[$id] = $id;
            }
        }

        return array_map(static fn (array $author): string => $author['username'], $this->comments->findAuthors(array_values($ids)));
    }

    /**
     * @param DiscussionComment[] $comments newest-first, as returned by the admin repository
     * @param array<int, int> $replyCounts all replies by root id, also those that are not among $comments
     * @return list<array{comment: DiscussionComment, replies: list<DiscussionComment>, replyLabel: string, hasMore: bool, orphan: bool}>
     */
    private function buildThreads(array $comments, array $replyCounts): array
    {
        /** @var array<int, DiscussionComment> $roots root comments keyed by id, in encounter order */
        $roots = [];
        foreach ($comments as $comment) {
            if (! $comment->isReply()) {
                $roots[(int) $comment->getId()] = $comment;
            }
        }

        /** @var array<int, list<DiscussionComment>> $repliesByRoot replies grouped by root id */
        $repliesByRoot = [];
        /** @var list<DiscussionComment> $orphans replies whose parent is no longer a visible root */
        $orphans = [];
        foreach ($comments as $comment) {
            if (! $comment->isReply()) {
                continue;
            }

            $parentId = (int) $comment->getParent()?->getId();
            if (isset($roots[$parentId])) {
                $repliesByRoot[$parentId][] = $comment;
            } else {
                $orphans[] = $comment;
            }
        }

        $sortByCreated = static fn (DiscussionComment $a, DiscussionComment $b): int => $a->getCreatedAt() <=> $b->getCreatedAt();

        $threads = [];
        foreach ($roots as $rootId => $root) {
            $replies = $repliesByRoot[$rootId] ?? [];
            usort($replies, $sortByCreated);
            $threads[] = [
                'comment' => $root,
                'replies' => $replies,
                'replyLabel' => $this->countLabel->replies($replyCounts[$rootId] ?? count($replies)),
                'hasMore' => ($replyCounts[$rootId] ?? 0) > count($replies),
                'orphan' => false,
            ];
        }

        foreach ($orphans as $orphan) {
            $threads[] = [
                'comment' => $orphan,
                'replies' => [],
                'replyLabel' => $this->countLabel->replies(0),
                'hasMore' => false,
                'orphan' => true,
            ];
        }

        return $threads;
    }

    #[Route('/comment/{id}/{action}', name: 'bolt_discussion_admin_action', methods: ['POST'], requirements: ['id' => '\d+', 'action' => 'delete|restore|spam'])]
    public function action(DiscussionComment $comment, string $action, Request $request): RedirectResponse
    {
        if (! $this->isCsrfTokenValid(self::CSRF_ID, (string) $request->request->get('_token'))) {
            $this->addFlash('danger', $this->translator->trans('Invalid security token.', [], self::DOMAIN));

            return $this->redirectBack($comment, $request);
        }

        $flashKey = match ($action) {
            'delete' => 'Comment #%id% deleted.',
            'restore' => 'Comment #%id% approved.',
            'spam' => 'Comment #%id% marked as spam.',
            default => throw new BadRequestHttpException('Unknown moderation action.'),
        };

        // Doctrine clears the id of a removed entity.
        $id = $comment->getId();
        match ($action) {
            'delete' => $this->manager->deleteComment($comment),
            'restore' => $this->manager->setStatus($comment, CommentStatus::Published),
            default => $this->manager->setStatus($comment, CommentStatus::Spam),
        };

        $this->addFlash('success', $this->translator->trans($flashKey, ['%id%' => $id], self::DOMAIN));

        return $this->redirectBack($comment, $request);
    }

    private function redirectBack(DiscussionComment $comment, Request $request): RedirectResponse
    {
        if ($request->request->get('return') === 'pending') {
            return $this->redirectToRoute('bolt_discussion_admin_pending');
        }
        $parent = $comment->getParent();
        if ($parent !== null && $request->request->get('return') === 'replies') {
            return $this->redirectToRoute('bolt_discussion_admin_replies', ['id' => $parent->getId()]);
        }

        // The posted reference is only a convenience for returning to the right
        // listing. Fall back to the comment's own (always valid) reference when
        // it is missing or malformed, so a crafted value cannot break route
        // generation (InvalidParameterException => 500).
        $reference = (string) $request->request->get('reference', '');
        if (! DiscussionReference::isValid($reference)) {
            $reference = $comment->getReference();
        }

        return $this->redirectToRoute('bolt_discussion_admin_thread', ['reference' => $reference]);
    }
}
