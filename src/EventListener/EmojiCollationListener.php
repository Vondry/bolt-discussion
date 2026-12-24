<?php

declare(strict_types=1);

namespace Bolt\Discussion\EventListener;

use Bolt\Discussion\Entity\DiscussionReaction;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\ORM\Event\LoadClassMetadataEventArgs;
use Doctrine\ORM\Events;

/**
 * Compares emoji byte by byte on MySQL and MariaDB. In `utf8mb4_general_ci`, the default of
 * MariaDB before 11.5 and of MySQL 5.7, and in `utf8mb4_unicode_ci`, all emoji are equal: 👍 and
 * 😂 would be the same reaction.
 *
 * A listener rather than an option of the column, because other databases don't know the
 * collation and would refuse to create the table.
 */
#[AsDoctrineListener(event: Events::loadClassMetadata)]
final class EmojiCollationListener
{
    public function loadClassMetadata(LoadClassMetadataEventArgs $event): void
    {
        $metadata = $event->getClassMetadata();
        if ($metadata->getName() !== DiscussionReaction::class) {
            return;
        }

        if (! $event->getEntityManager()->getConnection()->getDatabasePlatform() instanceof AbstractMySQLPlatform) {
            return;
        }

        $mapping = $metadata->fieldMappings['emoji'];
        $mapping->options = [
            'collation' => 'utf8mb4_bin',
        ] + ($mapping->options ?? []);
    }
}
