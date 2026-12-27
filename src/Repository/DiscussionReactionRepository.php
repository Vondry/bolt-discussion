<?php

declare(strict_types=1);

namespace Bolt\Discussion\Repository;

use Bolt\Discussion\Entity\DiscussionComment;
use Bolt\Discussion\Entity\DiscussionReaction;
use Bolt\Discussion\Enum\CommentStatus;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<DiscussionReaction>
 */
class DiscussionReactionRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, DiscussionReaction::class);
    }

    /**
     * Hard-delete every reaction belonging to the given comments. Called when
     * comments are deleted so no reaction rows are left orphaned.
     *
     * @param int[] $commentIds
     */
    public function deleteForComments(array $commentIds): void
    {
        if ($commentIds === []) {
            return;
        }

        $this->createQueryBuilder('r')
            ->delete()
            ->andWhere('r.comment IN (:ids)')
            ->setParameter('ids', $commentIds)
            ->getQuery()
            ->execute();
    }

    /**
     * Removes the reactions to a comment and to all its replies.
     */
    public function deleteForThread(DiscussionComment $comment): void
    {
        $this->getEntityManager()
            ->createQuery('DELETE FROM ' . DiscussionReaction::class . ' r WHERE r.comment = :comment OR r.comment IN (SELECT c.id FROM ' . DiscussionComment::class . ' c WHERE c.parent = :comment)')
            ->setParameter('comment', $comment)
            ->execute();
    }

    /**
     * Removes the reactions to deleted comments, which versions before 2.2 kept.
     */
    public function purgeDeleted(): void
    {
        $this->getEntityManager()
            ->createQuery('DELETE FROM ' . DiscussionReaction::class . ' r WHERE r.comment IN (SELECT c.id FROM ' . DiscussionComment::class . ' c WHERE c.status = :deleted)')
            ->setParameter('deleted', CommentStatus::Deleted)
            ->execute();
    }

    /**
     * @return int how many reactions had one
     */
    public function clearIpHashes(): int
    {
        $cleared = $this->createQueryBuilder('r')
            ->update()
            ->set('r.ipHash', 'NULL')
            ->where('r.ipHash IS NOT NULL')
            ->getQuery()
            ->execute();

        return is_int($cleared) ? $cleared : 0;
    }

    public function findOneFor(int $commentId, string $emoji, string $visitorToken): ?DiscussionReaction
    {
        return $this->findOneBy([
            'comment' => $commentId,
            'emoji' => $emoji,
            'visitorToken' => $visitorToken,
        ]);
    }

    /**
     * Per-comment reaction summary for the given comments. Returns, keyed by
     * comment id, a map of emoji => ['count' => int, 'mine' => bool].
     *
     * @param int[] $commentIds
     * @return array<int, array<string, array{count: int, mine: bool}>>
     */
    public function summaryFor(array $commentIds, string $visitorToken): array
    {
        if ($commentIds === []) {
            return [];
        }

        /** @var list<array{comment_id: int|string, emoji: string, total: int|string, mine: int|string|null}> $rows */
        $rows = $this->createQueryBuilder('r')
            ->select('IDENTITY(r.comment) AS comment_id')
            ->addSelect('r.emoji AS emoji')
            ->addSelect('COUNT(r.id) AS total')
            ->addSelect('SUM(CASE WHEN r.visitorToken = :token THEN 1 ELSE 0 END) AS mine')
            ->andWhere('r.comment IN (:ids)')
            ->setParameter('ids', $commentIds)
            ->setParameter('token', $visitorToken)
            ->groupBy('comment_id')
            ->addGroupBy('r.emoji')
            ->getQuery()
            ->getResult();

        $summary = [];
        foreach ($rows as $row) {
            $commentId = (int) $row['comment_id'];
            $summary[$commentId][(string) $row['emoji']] = [
                'count' => (int) $row['total'],
                'mine' => ((int) $row['mine']) > 0,
            ];
        }

        return $summary;
    }
}
