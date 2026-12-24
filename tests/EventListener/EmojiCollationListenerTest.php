<?php

declare(strict_types=1);

namespace Bolt\Discussion\Tests\EventListener;

use Bolt\Discussion\Entity\DiscussionComment;
use Bolt\Discussion\Entity\DiscussionReaction;
use Bolt\Discussion\EventListener\EmojiCollationListener;
use Doctrine\Common\EventManager;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Events;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * In `utf8mb4_general_ci` and `utf8mb4_unicode_ci`, all emoji are equal to each other.
 */
class EmojiCollationListenerTest extends TestCase
{
    /**
     * @return iterable<string, array{'pdo_mysql'|'pdo_pgsql'|'pdo_sqlite', string, bool}>
     */
    public static function databases(): iterable
    {
        yield 'MariaDB' => ['pdo_mysql', '10.11.0-MariaDB', true];
        yield 'MySQL' => ['pdo_mysql', '8.4.0', true];
        yield 'PostgreSQL' => ['pdo_pgsql', '16', false];
        yield 'SQLite' => ['pdo_sqlite', '3', false];
    }

    /**
     * @param 'pdo_mysql'|'pdo_pgsql'|'pdo_sqlite' $driver
     */
    #[DataProvider('databases')]
    public function testEmojiColumnComparesExactlyOnMysql(string $driver, string $version, bool $binary): void
    {
        $em = $this->entityManager($driver, $version);

        self::assertSame(
            $binary ? 'utf8mb4_bin' : null,
            $em->getClassMetadata(DiscussionReaction::class)->fieldMappings['emoji']->options['collation'] ?? null
        );
        self::assertSame([], $em->getClassMetadata(DiscussionComment::class)->fieldMappings['reference']->options ?? []);
        if ($binary) {
            $sql = implode("\n", (new SchemaTool($em))->getCreateSchemaSql([
                $em->getClassMetadata(DiscussionReaction::class),
                $em->getClassMetadata(DiscussionComment::class),
            ]));
            self::assertMatchesRegularExpression('/emoji VARCHAR\(16\)[^,]*COLLATE `?utf8mb4_bin/', $sql);
            self::assertSame(1, mb_substr_count($sql, 'utf8mb4_bin'), 'No other column is changed.');
        }
    }

    /**
     * @param 'pdo_mysql'|'pdo_pgsql'|'pdo_sqlite' $driver
     */
    private function entityManager(string $driver, string $version): EntityManager
    {
        $root = \dirname(__DIR__, 2);
        $config = ORMSetup::createAttributeMetadataConfig([$root . '/src/Entity', $root . '/vendor/bolt/core/src/Entity'], true);
        $config->setProxyDir(sys_get_temp_dir());
        $config->setProxyNamespace('BoltDiscussionTestProxies');

        $events = new EventManager();
        if (class_exists(EmojiCollationListener::class)) {
            $events->addEventListener(Events::loadClassMetadata, new EmojiCollationListener());
        }
        // With a server version, Doctrine needs no connection to pick the platform.
        return new EntityManager(DriverManager::getConnection([
            'driver' => $driver,
            'serverVersion' => $version,
        ], $config), $config, $events);
    }
}
