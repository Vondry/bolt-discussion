<?php

declare(strict_types=1);

use Rector\Caching\ValueObject\Storage\FileCacheStorage;
use Rector\Config\RectorConfig;
use Rector\Doctrine\Orm37\Rector\MethodCall\DoctrineQueryBuilderSortDirectionRector;

return RectorConfig::configure()
    ->withCache('./var/cache/rector', FileCacheStorage::class)
    ->withPaths(['./src', './tests'])
    ->withImportNames()
    ->withParallel(timeoutSeconds: 180, jobSize: 10)
    ->withPhpSets()
    ->withPreparedSets(
        typeDeclarations: true,
        symfonyCodeQuality: true,
    )
    ->withComposerBased(
        twig: true,
        doctrine: true,
        phpunit: true,
        symfony: true,
    )
    ->withSkip([
        // AssetInjectionSubscriberTest checks the subscribed events through getSubscribedEvents().
        Rector\Symfony\CodeQuality\Rector\Class_\EventSubscriberToAttributeRector::class,
        // \SortDirection comes from symfony/polyfill-php86, which only doctrine/orm 3.7+ requires;
        // Bolt allows doctrine/orm ^3.5, so the sort directions stay strings.
        DoctrineQueryBuilderSortDirectionRector::class,
    ]);
