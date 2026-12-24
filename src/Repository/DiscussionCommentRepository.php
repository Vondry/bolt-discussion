<?php

declare(strict_types=1);

namespace Bolt\Discussion\Repository;

use Bolt\Discussion\Entity\DiscussionComment;
use Bolt\Discussion\Enum\CommentStatus;
use Bolt\Discussion\PollCursor;
use Bolt\Entity\User;
use DateTimeImmutable;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<DiscussionComment>
 */
class DiscussionCommentRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, DiscussionComment::class);
    }

    /**
     * All visible comments for a discussion, ordered oldest-first so the JS can
     * assemble the (one-level) tree. When $sinceId is given, only newer rows are
     * returned (used by polling). The result is capped so a polling request
     * cannot bypass normal pagination and return an unbounded thread.
     *
     * @return DiscussionComment[]
     */
    public function findThread(string $reference, ?int $sinceId = null, bool $includePending = false, int $limit = 100): array
    {
        $qb = $this->visible($reference, $includePending)
            ->orderBy('c.createdAt', 'ASC')
            ->addOrderBy('c.id', 'ASC')
            ->setMaxResults(max(1, min($limit, 100)));

        if ($sinceId !== null) {
            $qb->andWhere('c.id > :sinceId')->setParameter('sinceId', $sinceId);
        }

        return $this->comments($qb);
    }

    /**
     * Visible comments that were added or changed after $cursor, in the order of the change:
     * unlike an id, that also finds an older comment that has just been approved.
     *
     * @return DiscussionComment[]
     */
    public function findChanges(string $reference, PollCursor $cursor, bool $includePending, int $limit): array
    {
        return $this->comments(
            $this->visible($reference, $includePending)
                ->andWhere('c.updatedAt > :time OR (c.updatedAt = :time AND c.id > :id)')
                ->setParameter('time', $cursor->time, Types::DATETIME_IMMUTABLE)
                ->setParameter('id', $cursor->id)
                ->orderBy('c.updatedAt', 'ASC')
                ->addOrderBy('c.id', 'ASC')
                ->setMaxResults($limit)
        );
    }

    /**
     * A cursor-paginated page of root comments, newest first. When $beforeId is
     * given, only roots older than it are returned ("load more"). At most $limit
     * rows are returned; callers may request limit+1 to detect further pages.
     *
     * @return DiscussionComment[]
     */
    public function findRootsPage(string $reference, ?int $beforeId, int $limit, bool $includePending = false): array
    {
        $qb = $this->createQueryBuilder('c')
            ->andWhere('c.reference = :reference')
            ->andWhere('c.parent IS NULL')
            ->andWhere('c.status IN (:statuses)')
            ->setParameter('reference', $reference)
            ->setParameter('statuses', $this->visibleStatuses($includePending))
            ->orderBy('c.id', 'DESC')
            ->setMaxResults($limit);

        if ($beforeId !== null) {
            $qb->andWhere('c.id < :beforeId')->setParameter('beforeId', $beforeId);
        }

        return $this->comments($qb);
    }

    /**
     * How many visible replies each of the given root comments has.
     *
     * @param int[] $rootIds
     * @return array<int, int> by root id; roots without replies are left out
     */
    public function countReplies(array $rootIds, bool $includePending = false): array
    {
        if ($rootIds === []) {
            return [];
        }

        /** @var list<array{root: int|string, total: int|string}> $rows */
        $rows = $this->createQueryBuilder('c')
            ->select('IDENTITY(c.parent) AS root')
            ->addSelect('COUNT(c.id) AS total')
            ->andWhere('c.parent IN (:rootIds)')
            ->andWhere('c.status IN (:statuses)')
            ->setParameter('rootIds', $rootIds)
            ->setParameter('statuses', $this->visibleStatuses($includePending))
            ->groupBy('root')
            ->getQuery()
            ->getResult();

        $counts = [];
        foreach ($rows as $row) {
            $counts[(int) $row['root']] = (int) $row['total'];
        }

        return $counts;
    }

    /**
     * All visible replies belonging to the given root comments, oldest first.
     *
     * @param int[] $rootIds
     * @return DiscussionComment[]
     */
    public function findRepliesForRoots(array $rootIds, bool $includePending = false): array
    {
        if ($rootIds === []) {
            return [];
        }

        return $this->comments(
            $this->createQueryBuilder('c')
                ->andWhere('c.parent IN (:rootIds)')
                ->andWhere('c.status IN (:statuses)')
                ->setParameter('rootIds', $rootIds)
                ->setParameter('statuses', $this->visibleStatuses($includePending))
                ->orderBy('c.id', 'ASC')
        );
    }

    /**
     * Visible replies of one root comment that are newer than $afterId, oldest first.
     *
     * @return DiscussionComment[]
     */
    public function findRepliesAfter(string $reference, int $rootId, int $afterId, int $limit, bool $includePending = false): array
    {
        return $this->comments(
            $this->visible($reference, $includePending)
                ->andWhere('c.parent = :rootId')
                ->andWhere('c.id > :afterId')
                ->setParameter('rootId', $rootId)
                ->setParameter('afterId', $afterId)
                ->orderBy('c.id', 'ASC')
                ->setMaxResults($limit)
        );
    }

    /**
     * Which of the given comments are visible in the requested discussion. The set comes from
     * the polling client and is bounded by the caller.
     *
     * @param int[] $ids
     * @return list<int>
     */
    public function findVisibleIds(string $reference, array $ids, bool $includePending = false): array
    {
        if ($ids === []) {
            return [];
        }

        /** @var list<int|string> $visible */
        $visible = $this->visible($reference, $includePending)
            ->select('c.id')
            ->andWhere('c.id IN (:ids)')
            ->setParameter('ids', $ids)
            ->orderBy('c.id', 'ASC')
            ->getQuery()
            ->getSingleColumnResult();

        return array_map(intval(...), $visible);
    }

    /**
     * The avatars of the given Bolt users. Loading the users themselves would take two queries
     * each, because Doctrine also loads their login tokens.
     *
     * @param int[] $userIds
     * @return array<int, string> by user id; users without an avatar are left out
     */
    public function findAvatars(array $userIds): array
    {
        if ($userIds === []) {
            return [];
        }

        /** @var list<array{id: int|string, avatar: string|null}> $rows */
        $rows = $this->getEntityManager()
            ->createQueryBuilder()
            ->select('u.id', 'u.avatar')
            ->from(User::class, 'u')
            ->where('u.id IN (:ids)')
            ->setParameter('ids', $userIds)
            ->getQuery()
            ->getArrayResult();

        $avatars = [];
        foreach ($rows as $row) {
            if ($row['avatar'] !== null && $row['avatar'] !== '') {
                $avatars[(int) $row['id']] = $row['avatar'];
            }
        }

        return $avatars;
    }

    /**
     * Direct replies of the given comment, regardless of status. Used when a
     * root comment is deleted so its whole thread can be removed with it.
     *
     * @return DiscussionComment[]
     */
    public function findReplies(DiscussionComment $parent): array
    {
        return $this->findBy(['parent' => $parent]);
    }

    public function countPublished(string $reference): int
    {
        return (int) $this->visible($reference, false)
            ->select('COUNT(c.id)')
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * Distinct discussion references with comment counts, for the admin overview. The one with
     * the latest comment comes first.
     *
     * @return array<int, array{reference: string, total: int, pending: int, last: DateTimeImmutable}>
     */
    public function findReferencesOverview(int $offset = 0, ?int $limit = null): array
    {
        /** @var list<array{reference: string, total: int|string, pending: int|string|null, last: DateTimeImmutable|string}> $rows */
        $rows = $this->createQueryBuilder('c')
            ->select('c.reference AS reference')
            ->addSelect('COUNT(c.id) AS total')
            ->addSelect('SUM(CASE WHEN c.status = :pending THEN 1 ELSE 0 END) AS pending')
            ->addSelect('MAX(c.createdAt) AS last')
            ->andWhere('c.status != :deleted')
            ->setParameter('pending', CommentStatus::Pending->value)
            ->setParameter('deleted', CommentStatus::Deleted->value)
            ->groupBy('c.reference')
            ->orderBy('last', 'DESC')
            ->addOrderBy('c.reference', 'ASC')
            ->setFirstResult($offset)
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();

        return array_map(static fn (array $r): array => [
            'reference' => (string) $r['reference'],
            'total' => (int) $r['total'],
            'pending' => (int) $r['pending'],
            'last' => $r['last'] instanceof DateTimeImmutable
                ? $r['last']
                : new DateTimeImmutable((string) $r['last']),
        ], $rows);
    }

    public function countReferences(): int
    {
        return (int) $this->createQueryBuilder('c')
            ->select('COUNT(DISTINCT c.reference)')
            ->andWhere('c.status != :deleted')
            ->setParameter('deleted', CommentStatus::Deleted)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * What stands at the top level of the admin thread view (any non-deleted status), newest
     * first: root comments, and replies that lost theirs.
     *
     * @return DiscussionComment[]
     */
    public function findRootsForAdmin(string $reference, int $offset, int $limit): array
    {
        return $this->comments(
            $this->rootsForAdmin($reference)
                ->orderBy('c.createdAt', 'DESC')
                ->addOrderBy('c.id', 'DESC')
                ->setFirstResult($offset)
                ->setMaxResults($limit)
        );
    }

    public function countRootsForAdmin(string $reference): int
    {
        return (int) $this->rootsForAdmin($reference)
            ->select('COUNT(c.id)')
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * The replies (any non-deleted status) of the given root comments, newest first.
     *
     * @param int[] $rootIds
     * @return DiscussionComment[]
     */
    public function findRepliesForAdmin(array $rootIds): array
    {
        if ($rootIds === []) {
            return [];
        }

        return $this->comments(
            $this->createQueryBuilder('c')
                ->andWhere('c.parent IN (:rootIds)')
                ->andWhere('c.status != :deleted')
                ->setParameter('rootIds', $rootIds)
                ->setParameter('deleted', CommentStatus::Deleted)
                ->orderBy('c.createdAt', 'DESC')
                ->addOrderBy('c.id', 'DESC')
        );
    }

    /**
     * How many comments of any non-deleted status a discussion has.
     */
    public function countForAdmin(string $reference): int
    {
        return (int) $this->createQueryBuilder('c')
            ->select('COUNT(c.id)')
            ->andWhere('c.reference = :reference')
            ->andWhere('c.status != :deleted')
            ->setParameter('reference', $reference)
            ->setParameter('deleted', CommentStatus::Deleted)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * Comments of all discussions that wait for approval, the oldest first.
     *
     * @return DiscussionComment[]
     */
    public function findPending(int $offset, int $limit): array
    {
        return $this->comments(
            $this->createQueryBuilder('c')
                ->andWhere('c.status = :pending')
                ->setParameter('pending', CommentStatus::Pending)
                ->orderBy('c.createdAt', 'ASC')
                ->addOrderBy('c.id', 'ASC')
                ->setFirstResult($offset)
                ->setMaxResults($limit)
        );
    }

    public function countPending(): int
    {
        return $this->count(['status' => CommentStatus::Pending]);
    }

    /**
     * Removes the rows of deleted comments, which versions before 2.2 kept.
     *
     * @return int how many
     */
    public function purgeDeleted(): int
    {
        $purge = fn (string $condition): mixed => $this->getEntityManager()
            ->createQuery('DELETE FROM ' . DiscussionComment::class . ' c WHERE c.status = :deleted AND ' . $condition)
            ->setParameter('deleted', CommentStatus::Deleted)
            ->execute();

        // Replies first, they point at their root.
        $replies = $purge('c.parent IS NOT NULL');
        $roots = $purge('c.parent IS NULL AND c.id NOT IN (SELECT IDENTITY(r.parent) FROM ' . DiscussionComment::class . ' r WHERE r.parent IS NOT NULL)');

        return (is_int($replies) ? $replies : 0) + (is_int($roots) ? $roots : 0);
    }

    /**
     * @return int how many comments had one
     */
    public function clearIpHashes(): int
    {
        $cleared = $this->createQueryBuilder('c')
            ->update()
            ->set('c.ipHash', 'NULL')
            ->where('c.ipHash IS NOT NULL')
            ->getQuery()
            ->execute();

        return is_int($cleared) ? $cleared : 0;
    }

    /**
     * Comments the visitor may see. A reply also needs a visible root: the page shows it only
     * below one.
     */
    private function visible(string $reference, bool $includePending): QueryBuilder
    {
        return $this->createQueryBuilder('c')
            ->leftJoin('c.parent', 'p')
            ->andWhere('c.reference = :reference')
            ->andWhere('c.status IN (:statuses)')
            ->andWhere('p.id IS NULL OR p.status IN (:statuses)')
            ->setParameter('reference', $reference)
            ->setParameter('statuses', $this->visibleStatuses($includePending));
    }

    private function rootsForAdmin(string $reference): QueryBuilder
    {
        return $this->createQueryBuilder('c')
            ->leftJoin('c.parent', 'p')
            ->andWhere('c.reference = :reference')
            ->andWhere('c.status != :deleted')
            ->andWhere('p.id IS NULL OR p.status = :deleted')
            ->setParameter('reference', $reference)
            ->setParameter('deleted', CommentStatus::Deleted);
    }

    /**
     * @return CommentStatus[]
     */
    private function visibleStatuses(bool $includePending): array
    {
        $statuses = CommentStatus::publicStatuses();
        if ($includePending) {
            $statuses[] = CommentStatus::Pending;
        }

        return $statuses;
    }

    /**
     * @return list<DiscussionComment>
     */
    private function comments(QueryBuilder $qb): array
    {
        /** @var list<DiscussionComment> $comments */
        $comments = $qb->getQuery()->getResult();

        return $comments;
    }
}
