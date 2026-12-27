<?php

declare(strict_types=1);

namespace Bolt\Discussion\Service;

use Bolt\Discussion\DiscussionReference;
use Bolt\Discussion\Entity\DiscussionComment;
use Bolt\Discussion\Entity\DiscussionReaction;
use Bolt\Discussion\Enum\CommentStatus;
use Bolt\Discussion\Exception\RateLimitException;
use Bolt\Discussion\Exception\ValidationException;
use Bolt\Discussion\PollCursor;
use Bolt\Discussion\Repository\DiscussionCommentRepository;
use Bolt\Discussion\Repository\DiscussionReactionRepository;
use Bolt\Utils\ThumbnailHelper;
use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Stringable;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Role\RoleHierarchyInterface;

/**
 * Orchestrates reading and writing discussions: validation, one-level threading,
 * moderation/spam decisions, reactions, and serialization for the JSON API.
 */
class DiscussionManager
{
    private const POLL_BATCH_SIZE = 100;

    /**
     * Replies per root comment that are loaded at a time.
     */
    private const REPLIES_SIZE = 20;

    /**
     * Replies that the root comments of a page share, so many popular ones do not make it huge.
     */
    private const REPLIES_PER_PAGE = 60;

    /**
     * What each root comment gets at least.
     */
    private const MIN_REPLIES_SIZE = 3;

    /**
     * What the database can store.
     */
    private const MAX_NAME_LENGTH = 191;

    /**
     * No id has more digits.
     */
    private const MAX_ID_LENGTH = 20;

    /**
     * Who gets the staff badge: those who may moderate, see VisitorTokenProvider::isModerator().
     */
    private const STAFF_ROLE = 'ROLE_EDITOR';

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly DiscussionCommentRepository $comments,
        private readonly DiscussionReactionRepository $reactions,
        private readonly DiscussionConfig $config,
        private readonly SpamChecker $spamChecker,
        private readonly VisitorTokenProvider $visitor,
        private readonly ThumbnailHelper $thumbnails,
        #[Autowire(param: 'kernel.secret')]
        private readonly string $ipHashKey,
        private readonly RoleHierarchyInterface $roles,
    ) {
    }

    /**
     * @param array<string, mixed> $input
     * @return array{status: string, comment: array<string, mixed>|null}
     */
    public function createComment(string $reference, array $input, Request $request): array
    {
        if (! DiscussionReference::isValid($reference)) {
            throw new ValidationException('Invalid discussion reference.');
        }

        // Lengths come first: without PCRE's JIT, the mb_trim() of PHP 8.2 and 8.3 (a polyfill)
        // takes seconds for some thousand spaces.
        $body = $this->optionalString($input['body'] ?? null);
        if (mb_strlen($body) > $this->config->maxLength()) {
            throw new ValidationException('Comment is too long (max %max% characters).', ['%max%' => $this->config->maxLength()]);
        }
        $body = mb_trim($body);
        if ($body === '') {
            throw new ValidationException('Comment cannot be empty.');
        }

        $user = $this->visitor->getUser();
        $authorName = mb_trim(mb_substr($this->optionalString($input['authorName'] ?? null), 0, self::MAX_NAME_LENGTH));
        if ($user !== null) {
            // Whatever the request sends: an account can't write under the name of somebody else.
            $displayName = $user->getDisplayName();
            $authorName = $displayName !== '' ? $displayName : $user->getUserIdentifier();
        } elseif ($authorName === '' && $this->config->requireName()) {
            throw new ValidationException('Please provide your name.');
        } elseif ($authorName === '') {
            $authorName = 'Anonymous';
        }

        // A filled honeypot is an almost-certain bot. Drop it without writing to
        // the database (so it can't be used to flood storage) and without tipping
        // the bot off — return a plausible "published" response with no payload.
        if ($this->spamChecker->isHoneypotTripped($this->optionalString($input['website'] ?? null))) {
            return [
                'status' => CommentStatus::Published->value,
                'comment' => null,
            ];
        }

        $parent = $this->resolveParent($input['parentId'] ?? null, $reference);

        // Decide the moderation status.
        if ($user !== null) {
            $status = CommentStatus::Published;
        } else {
            // Rate-limit every anonymous write — including regex-flagged spam — so
            // a single IP cannot flood the table regardless of content.
            $retryAfter = $this->spamChecker->commentRetryAfter($this->visitorKey($request->getClientIp()));
            if ($retryAfter !== null) {
                throw new RateLimitException('You are posting too quickly. Please wait a moment and try again.', $retryAfter);
            }

            $status = match ($this->spamChecker->matchesSpamRegex($authorName . "\n" . $body)) {
                true => CommentStatus::Spam,
                // The pattern is broken: let a person decide.
                null => CommentStatus::Pending,
                false => $this->config->isQueueModeration() ? CommentStatus::Pending : CommentStatus::Published,
            };
        }

        $comment = (new DiscussionComment())
            ->setReference($reference)
            ->setParent($parent)
            ->setAuthor($user)
            ->setAuthorName(mb_substr($authorName, 0, self::MAX_NAME_LENGTH))
            ->setBody($body)
            ->setStatus($status);

        $this->em->persist($comment);
        $this->em->flush();

        // Spam is accepted silently (no hint to bots) but never returned.
        $visible = $status !== CommentStatus::Spam;

        return [
            'status' => $status->value,
            'comment' => $visible ? $this->serializeComments([$comment], [])[0] : null,
        ];
    }

    /**
     * Delete a comment for good and, when it is a root, its whole thread:
     * nothing of what the authors wrote stays in the database. Replies and
     * reactions are removed explicitly rather than by the foreign keys, which
     * SQLite only enforces when they are switched on.
     */
    public function deleteComment(DiscussionComment $comment): void
    {
        $this->em->wrapInTransaction(function () use ($comment): void {
            $this->reactions->deleteForThread($comment);
            if (! $comment->isReply()) {
                $this->comments->deleteReplies($comment);
            }
            $this->em->remove($comment);
        });
    }

    public function setStatus(DiscussionComment $comment, CommentStatus $status): void
    {
        $comment->setStatus($status);

        // Replies appear and disappear with their root, so for polls they change with it.
        if (! $comment->isReply()) {
            $this->comments->touchReplies($comment);
        }

        $this->em->flush();
    }

    /**
     * Flat, serialized list of visible comments for a discussion with an id above
     * $sinceId. Only scripts from before 2.2 poll like this, see getChanges().
     *
     * @return array{comments: list<array<string, mixed>>, lastId: int, serverTime: string}
     */
    public function getThread(string $reference, ?int $sinceId, bool $includePending): array
    {
        $entities = $this->comments->findThread($reference, $sinceId, $includePending, self::POLL_BATCH_SIZE);

        return [
            'comments' => $this->serializeComments($entities, $this->reactionSummary($this->ids($entities))),
            'lastId' => max([$sinceId ?? 0, ...$this->ids($entities)]),
            'serverTime' => (new DateTimeImmutable())->format(DateTimeInterface::ATOM),
        ];
    }

    /**
     * Visible comments that were added, edited or approved after $cursor. The
     * client merges them by id and continues with the returned cursor.
     *
     * @return array{comments: list<array<string, mixed>>, lastId: int, cursor: string, serverTime: string}
     */
    public function getChanges(string $reference, PollCursor $cursor, bool $includePending): array
    {
        // Taken before the query, so nothing is saved unseen in between.
        $next = PollCursor::now();
        $entities = $this->comments->findChanges($reference, $cursor, $includePending, self::POLL_BATCH_SIZE);
        if (count($entities) === self::POLL_BATCH_SIZE) {
            $last = $entities[array_key_last($entities)];
            $next = new PollCursor($last->getUpdatedAt(), (int) $last->getId());
        }

        return [
            'comments' => $this->serializeComments($entities, $this->reactionSummary($this->ids($entities))),
            'lastId' => max([0, ...$this->ids($entities)]),
            'cursor' => $next->toString(),
            'serverTime' => (new DateTimeImmutable())->format(DateTimeInterface::ATOM),
        ];
    }

    /**
     * A cursor-paginated page of root comments (newest first) together with
     * their oldest replies. Pass $beforeId (the oldest root id already loaded) to
     * fetch the next, older page via "Load more". $perPage can make the page smaller
     * than the site has configured, not larger. A root comment says how many
     * replies it has (`replyCount`) and, unless all are included, where
     * getReplies() continues (`moreRepliesAfter`).
     *
     * @return array{comments: list<array<string, mixed>>, lastId: int, cursor: string, hasMore: bool, nextBefore: int|null, serverTime: string}
     */
    public function getPage(string $reference, ?int $beforeId, ?int $perPage, bool $includePending): array
    {
        $cursor = PollCursor::now();
        $perPage = min($this->config->clampPageSize($perPage ?? $this->config->pageSize()), $this->config->pageSize());

        // Fetch one extra root to detect whether older pages exist.
        $roots = $this->comments->findRootsPage($reference, $beforeId, $perPage + 1, $includePending);
        $hasMore = count($roots) > $perPage;
        if ($hasMore) {
            $roots = array_slice($roots, 0, $perPage);
        }

        $rootIds = $this->ids($roots);
        $counts = $this->comments->countReplies($rootIds, $includePending);
        $limit = min(self::REPLIES_SIZE, max(self::MIN_REPLIES_SIZE, intdiv(self::REPLIES_PER_PAGE, max(1, count($counts)))));
        $replies = max([0, ...$counts]) <= $limit
            ? $this->comments->findRepliesForRoots(array_keys($counts), $includePending)
            : $this->comments->findFirstReplies(array_keys($counts), $limit, $includePending);
        $moreRepliesAfter = [];
        foreach ($replies as $reply) {
            // The replies are in the order of their ids.
            $rootId = (int) $reply->getParent()?->getId();
            if (($counts[$rootId] ?? 0) > $limit) {
                $moreRepliesAfter[$rootId] = (int) $reply->getId();
            }
        }

        $entities = [...$roots, ...$replies];
        $comments = $this->serializeComments($entities, $this->reactionSummary($this->ids($entities)));
        foreach ($rootIds as $index => $rootId) {
            $comments[$index]['replyCount'] = $counts[$rootId] ?? 0;
            $comments[$index]['moreRepliesAfter'] = $moreRepliesAfter[$rootId] ?? null;
        }

        return [
            'comments' => $comments,
            'lastId' => max([0, ...$this->ids($entities)]),
            // Where the first poll starts.
            'cursor' => $cursor->toString(),
            'hasMore' => $hasMore,
            // Oldest root id in this page; the cursor for the next "Load more".
            'nextBefore' => $rootIds === [] ? null : min($rootIds),
            'serverTime' => (new DateTimeImmutable())->format(DateTimeInterface::ATOM),
        ];
    }

    /**
     * The next replies of one root comment, after the id where the loaded ones
     * end.
     *
     * @return array{comments: list<array<string, mixed>>, moreRepliesAfter: int|null}
     */
    public function getReplies(string $reference, int $rootId, int $afterId, bool $includePending): array
    {
        // One extra to detect whether there are more.
        $replies = $this->comments->findRepliesAfter($reference, $rootId, $afterId, self::REPLIES_SIZE + 1, $includePending);
        $hasMore = count($replies) > self::REPLIES_SIZE;
        $replies = array_slice($replies, 0, self::REPLIES_SIZE);
        $ids = $this->ids($replies);

        return [
            'comments' => $this->serializeComments($replies, $this->reactionSummary($ids)),
            'moreRepliesAfter' => $hasMore ? max([0, ...$ids]) : null,
        ];
    }

    /**
     * Visibility and reaction snapshots for already-loaded comments. Missing
     * IDs represent comments that were deleted, marked as spam, or are otherwise
     * no longer visible to the current visitor.
     *
     * @param int[] $commentIds
     * @return array{
     *     removedCommentIds: int[],
     *     reactionUpdates: array<int, array{
     *         commentId: int,
     *         reactions: array<int, array{emoji: string, count: int, mine: bool}>
     *     }>
     * }
     */
    public function getPollUpdates(string $reference, array $commentIds, bool $includePending): array
    {
        $visibleIds = $this->comments->findVisibleIds($reference, $commentIds, $includePending);
        $summary = $this->reactionSummary($visibleIds);

        $updates = [];
        foreach ($visibleIds as $id) {
            $updates[] = [
                'commentId' => $id,
                'reactions' => $this->serializeReactions($summary[$id] ?? []),
            ];
        }

        return [
            'removedCommentIds' => array_values(array_diff($commentIds, $visibleIds)),
            'reactionUpdates' => $updates,
        ];
    }

    /**
     * Toggle a reaction for the current visitor. Returns the new aggregate.
     *
     * @return array{commentId: int, emoji: string, count: int, mine: bool}
     */
    public function toggleReaction(DiscussionComment $comment, string $emoji, Request $request): array
    {
        if (! $this->config->reactionsEnabled()) {
            throw new ValidationException('Reactions are disabled.');
        }
        if (! $this->config->isAllowedReaction($emoji)) {
            throw new ValidationException('Unknown reaction.');
        }

        // Switching on and off again counts too: each request writes to the database.
        // Logged-in users are capped at one reaction per emoji per comment.
        $retryAfter = $this->visitor->isLoggedIn()
            ? null
            : $this->spamChecker->reactionRetryAfter($this->visitorKey($request->getClientIp()));
        if ($retryAfter !== null) {
            throw new RateLimitException('You are reacting too quickly. Please slow down and try again.', $retryAfter);
        }

        $commentId = (int) $comment->getId();
        $token = $this->visitor->getToken();
        $existing = $this->reactions->findOneFor($commentId, $emoji, $token);

        // Snapshot the current count before mutating. The new aggregate is then
        // derived as snapshot ± 1, so we never query the entity manager after a
        // write — important because a flush that hits the unique constraint
        // closes the manager (see the concurrent-add handling below).
        $summary = $this->reactions->summaryFor([$commentId], $token);
        $current = $summary[$commentId][$emoji] ?? ['count' => 0, 'mine' => false];
        $count = $current['count'];
        $mineInSnapshot = $current['mine'];

        if ($existing !== null) {
            $this->em->remove($existing);
            $this->em->flush();
            $count = max(0, $count - 1);
            $mine = false;
        } else {
            $reaction = (new DiscussionReaction())
                ->setComment($comment)
                ->setEmoji($emoji)
                ->setVisitorToken($token);

            $countAlreadyIncludesMine = false;
            try {
                $this->em->persist($reaction);
                $this->em->flush();
            } catch (UniqueConstraintViolationException) {
                // A concurrent request inserted the identical (comment, emoji,
                // token) row first. The desired end state already holds, so this
                // is a success, not an error.
                $countAlreadyIncludesMine = $mineInSnapshot;
            }

            if (! $countAlreadyIncludesMine) {
                ++$count;
            }
            $mine = true;
        }

        return [
            'commentId' => $commentId,
            'emoji' => $emoji,
            'count' => $count,
            'mine' => $mine,
        ];
    }

    private function resolveParent(mixed $parentId, string $reference): ?DiscussionComment
    {
        if ($parentId === null || $parentId === '') {
            return null;
        }

        if (! is_int($parentId) && ! is_string($parentId)) {
            throw new ValidationException('Invalid comment request.');
        }

        if (is_string($parentId)) {
            if (mb_strlen($parentId) > self::MAX_ID_LENGTH) {
                throw new ValidationException('The comment you are replying to no longer exists.');
            }
            $parentId = mb_trim($parentId);
            if ($parentId === '' || $parentId === '0') {
                return null;
            }
            if (! ctype_digit($parentId)) {
                throw new ValidationException('The comment you are replying to no longer exists.');
            }
        }

        $parentId = (int) $parentId;
        if ($parentId <= 0) {
            return null;
        }

        if (! $this->config->repliesEnabled()) {
            throw new ValidationException('Replies are disabled.');
        }

        $parent = $this->comments->find($parentId);
        if ($parent === null || $parent->getReference() !== $reference) {
            throw new ValidationException('The comment you are replying to no longer exists.');
        }
        if ($parent->isReply()) {
            throw new ValidationException('Replies cannot be nested deeper than one level.');
        }
        if ($parent->getStatus() !== CommentStatus::Published) {
            throw new ValidationException('You cannot reply to this comment.');
        }

        return $parent;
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
     * @param int[] $commentIds
     * @return array<int, array<string, array{count: int, mine: bool}>>
     */
    private function reactionSummary(array $commentIds): array
    {
        return $this->reactions->summaryFor($commentIds, $this->visitor->getExistingToken() ?? '');
    }

    /**
     * @param DiscussionComment[] $comments
     * @param array<int, array<string, array{count: int, mine: bool}>> $reactions by comment id
     * @return list<array<string, mixed>> in the same order
     */
    private function serializeComments(array $comments, array $reactions): array
    {
        $authorIds = [];
        foreach ($comments as $comment) {
            $author = $comment->getAuthor();
            if ($author !== null) {
                $authorIds[$author->getId()] = $author->getId();
            }
        }
        $authors = $this->comments->findAuthors(array_values($authorIds));

        $data = [];
        foreach ($comments as $comment) {
            $author = $comment->getAuthor();
            $data[] = $this->serializeComment(
                $comment,
                $reactions[(int) $comment->getId()] ?? [],
                $author === null ? null : $authors[$author->getId()] ?? null
            );
        }

        return $data;
    }

    /**
     * @param array<string, array{count: int, mine: bool}> $reactionSummary
     * @param array{username: string, avatar: string, roles: list<string>}|null $author the account, if there is one
     * @return array<string, mixed>
     */
    private function serializeComment(DiscussionComment $comment, array $reactionSummary, ?array $author): array
    {
        $data = [
            'id' => (int) $comment->getId(),
            'parentId' => $comment->getParent()?->getId(),
            // Rows from before invalid UTF-8 was refused must not break the JSON.
            'author' => mb_scrub($comment->getAuthorName(), 'UTF-8'),
            // The staff badge depends on this, in the templates of themes too.
            'authenticated' => in_array(self::STAFF_ROLE, $this->roles->getReachableRoleNames($author['roles'] ?? []), true),
            'body' => mb_scrub($comment->getBody(), 'UTF-8'),
            'status' => $comment->getStatus()->value,
            'createdAt' => $comment->getCreatedAt()->format(DateTimeInterface::ATOM),
            'reactions' => $this->serializeReactions($reactionSummary),
        ];

        // Uses Bolt's thumbnail pipeline (the same /thumbs/… route Bolt renders
        // avatars with), so it works regardless of how asset packages are configured.
        $avatar = $author['avatar'] ?? '';
        if ($avatar !== '') {
            $data['avatarUrl'] = $this->thumbnails->path($avatar, 64, 64, null, null, 'crop');
        }

        return $data;
    }

    /**
     * The configured reactions that somebody has picked, in the configured order.
     * One that was removed from the configuration cannot be picked any more, so it
     * is not listed either.
     *
     * @param array<string, array{count: int, mine: bool}> $reactionSummary
     * @return list<array{emoji: string, count: int, mine: bool}>
     */
    private function serializeReactions(array $reactionSummary): array
    {
        $reactions = [];
        foreach ($this->config->reactions() as $emoji) {
            if (isset($reactionSummary[$emoji])) {
                $reactions[] = [
                    'emoji' => $emoji,
                    'count' => $reactionSummary[$emoji]['count'],
                    'mine' => $reactionSummary[$emoji]['mine'],
                ];
            }
        }

        return $reactions;
    }

    /**
     * Under which key the limits count a visitor: a hash, so no address ends up in
     * the cache. An IPv6 connection has a whole /64 network, and one key for it.
     */
    private function visitorKey(?string $ip): ?string
    {
        $address = $ip === null ? false : @inet_pton($ip);
        if ($address === false) {
            return null;
        }

        if (mb_strlen($address, '8bit') === 16) {
            $isIpv4 = str_starts_with($address, "\0\0\0\0\0\0\0\0\0\0\xff\xff");
            $address = $isIpv4 ? mb_substr($address, 12, null, '8bit') : mb_substr($address, 0, 8, '8bit');
        }

        return hash_hmac('sha256', 'bolt-discussion|' . bin2hex($address), $this->ipHashKey);
    }

    /**
     * Form fields arrive as raw bytes. Text that is not UTF-8 would be stored by
     * SQLite, and then no JSON with it could be written.
     */
    private function optionalString(mixed $value): string
    {
        if ($value === null) {
            return '';
        }

        if (is_bool($value)) {
            return $value ? '1' : '';
        }

        $text = is_scalar($value) || $value instanceof Stringable ? (string) $value : null;
        if ($text === null || ! mb_check_encoding($text, 'UTF-8') || str_contains($text, "\0")) {
            throw new ValidationException('Invalid comment request.');
        }

        return $text;
    }
}
