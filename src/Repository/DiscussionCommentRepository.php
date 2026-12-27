<?php

declare(strict_types=1);

namespace Bolt\Discussion\Repository;

use Bolt\Discussion\Entity\DiscussionComment;
use Bolt\Discussion\Enum\CommentStatus;
use Bolt\Discussion\PollCursor;
use Bolt\Entity\User;
use DateTimeImmutable;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<DiscussionComment>
 */
class DiscussionCommentRepository extends ServiceEntityRepository
{
    /**
     * What a moderator sees: everything except what versions before 2.2 marked as deleted.
     */
    private const ADMIN_STATUSES = [CommentStatus::Published, CommentStatus::Pending, CommentStatus::Spam];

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
        return $this->countRepliesWithStatus($rootIds, $this->visibleStatuses($includePending));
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
     * The $limit oldest visible replies of each of the given root comments, oldest first.
     *
     * @param int[] $rootIds
     * @return DiscussionComment[]
     */
    public function findFirstReplies(array $rootIds, int $limit, bool $includePending = false): array
    {
        return $this->findLimitedReplies($rootIds, $limit, $this->visibleStatuses($includePending), 'ASC');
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
     * What the pages show of the given Bolt users. Loading the users themselves would take two
     * queries each, because Doctrine also loads their login tokens.
     *
     * @param int[] $userIds
     * @return array<int, array{username: string, avatar: string, roles: list<string>}> by user id
     */
    public function findAuthors(array $userIds): array
    {
        if ($userIds === []) {
            return [];
        }

        /** @var list<array{id: int|string, username: string, avatar: string|null, roles: array<string>|null}> $rows */
        $rows = $this->getEntityManager()
            ->createQueryBuilder()
            ->select('u.id', 'u.username', 'u.avatar', 'u.roles')
            ->from(User::class, 'u')
            ->where('u.id IN (:ids)')
            ->setParameter('ids', $userIds)
            ->getQuery()
            ->getArrayResult();

        $authors = [];
        foreach ($rows as $row) {
            $authors[(int) $row['id']] = [
                'username' => $row['username'],
                'avatar' => $row['avatar'] ?? '',
                'roles' => array_values($row['roles'] ?? []),
            ];
        }

        return $authors;
    }

    /**
     * Direct replies of the given comment, regardless of status.
     *
     * @return DiscussionComment[]
     */
    public function findReplies(DiscussionComment $parent): array
    {
        return $this->findBy(['parent' => $parent]);
    }

    /**
     * Removes all replies of a comment, whatever their status. Their reactions have to go first.
     */
    public function deleteReplies(DiscussionComment $parent): void
    {
        $this->getEntityManager()
            ->createQuery('DELETE FROM ' . DiscussionComment::class . ' c WHERE c.parent = :parent')
            ->setParameter('parent', $parent)
            ->execute();
    }

    /**
     * Marks all replies of a comment as changed, so polls report them.
     */
    public function touchReplies(DiscussionComment $parent): void
    {
        $this->getEntityManager()
            ->createQuery('UPDATE ' . DiscussionComment::class . ' c SET c.updatedAt = :now WHERE c.parent = :parent')
            ->setParameter('now', new DateTimeImmutable(), Types::DATETIME_IMMUTABLE)
            ->setParameter('parent', $parent)
            ->execute();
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
     * The latest replies (any non-deleted status) of the given root comments, newest first; up
     * to $limit of each comment.
     *
     * @param int[] $rootIds
     * @return DiscussionComment[]
     */
    public function findRepliesForAdmin(array $rootIds, int $limit = PHP_INT_MAX): array
    {
        return $this->findLimitedReplies($rootIds, $limit, self::ADMIN_STATUSES, 'DESC');
    }

    /**
     * A page of the replies (any non-deleted status) of one root comment, newest first.
     *
     * @return DiscussionComment[]
     */
    public function findRepliesPageForAdmin(int $rootId, int $offset, int $limit): array
    {
        return $this->comments(
            $this->createQueryBuilder('c')
                ->andWhere('c.parent = :rootId')
                ->andWhere('c.status != :deleted')
                ->setParameter('rootId', $rootId)
                ->setParameter('deleted', CommentStatus::Deleted)
                ->orderBy('c.id', 'DESC')
                ->setFirstResult($offset)
                ->setMaxResults($limit)
        );
    }

    /**
     * How many replies of any non-deleted status each of the given root comments has.
     *
     * @param int[] $rootIds
     * @return array<int, int> by root id; roots without replies are left out
     */
    public function countRepliesForAdmin(array $rootIds): array
    {
        return $this->countRepliesWithStatus($rootIds, self::ADMIN_STATUSES);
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
        $purge = fn (string $condition, array $parameters = []): mixed => $this->getEntityManager()
            ->createQuery('DELETE FROM ' . DiscussionComment::class . ' c WHERE c.status = :deleted AND ' . $condition)
            ->execute(['deleted' => CommentStatus::Deleted, ...$parameters]);

        // Replies first, they point at their root.
        $replies = $purge('c.parent IS NOT NULL');
        // Read before, because MySQL can't delete from a table that a subquery reads.
        $answered = $this->createQueryBuilder('r')
            ->select('DISTINCT IDENTITY(r.parent)')
            ->join('r.parent', 'p')
            ->andWhere('p.status = :deleted')
            ->setParameter('deleted', CommentStatus::Deleted)
            ->getQuery()
            ->getSingleColumnResult();
        $roots = $answered === []
            ? $purge('c.parent IS NULL')
            : $purge('c.parent IS NULL AND c.id NOT IN (:answered)', ['answered' => $answered]);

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
     * @param int[] $rootIds
     * @param CommentStatus[] $statuses
     * @return array<int, int> by root id; roots without replies are left out
     */
    private function countRepliesWithStatus(array $rootIds, array $statuses): array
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
            ->setParameter('statuses', $statuses)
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
     * Up to $limit replies of each root comment, with two queries for any number of them. DQL has
     * no limit per group, and window functions need MySQL 8, so SQL puts the ids together.
     *
     * @param int[] $rootIds
     * @param CommentStatus[] $statuses
     * @param 'ASC'|'DESC' $direction
     * @return DiscussionComment[]
     */
    private function findLimitedReplies(array $rootIds, int $limit, array $statuses, string $direction): array
    {
        if ($rootIds === []) {
            return [];
        }

        $connection = $this->getEntityManager()->getConnection();
        $replies = $connection->getDatabasePlatform()->modifyLimitQuery(
            sprintf('SELECT id FROM %s WHERE parent_id = ? AND status IN (?) ORDER BY id %s', $this->getClassMetadata()->getTableName(), $direction),
            $limit
        );
        $statuses = array_map(static fn (CommentStatus $status): string => $status->value, $statuses);
        $parts = [];
        $parameters = [];
        $types = [];
        foreach (array_values($rootIds) as $index => $rootId) {
            $parts[] = sprintf('SELECT id FROM (%s) r%d', $replies, $index);
            array_push($parameters, $rootId, $statuses);
            array_push($types, ParameterType::INTEGER, ArrayParameterType::STRING);
        }
        $ids = $connection->executeQuery(implode(' UNION ALL ', $parts), $parameters, $types)->fetchFirstColumn();

        return $this->comments(
            $this->createQueryBuilder('c')
                ->andWhere('c.id IN (:ids)')
                ->setParameter('ids', $ids)
                ->orderBy('c.id', $direction)
        );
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
