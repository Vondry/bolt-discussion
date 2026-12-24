<?php

declare(strict_types=1);

namespace Bolt\Discussion\Tests\Controller;

use Bolt\Discussion\Controller\Api\DiscussionApiController;
use Bolt\Discussion\Controller\AssetController;
use Bolt\Discussion\Controller\Backend\DiscussionAdminController;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpKernel\Attribute\AsController;

/**
 * Bolt registers the extension's classes as private services. Symfony finds a controller among
 * them only if it is tagged as one: by its parent class or by the attribute. Without that, every
 * request to it fails with status 500.
 */
class ControllerServicesTest extends TestCase
{
    /**
     * @return iterable<string, array{class-string}>
     */
    public static function controllers(): iterable
    {
        yield 'API' => [DiscussionApiController::class];
        yield 'assets' => [AssetController::class];
        yield 'admin' => [DiscussionAdminController::class];
    }

    /**
     * @param class-string $controller
     */
    #[DataProvider('controllers')]
    public function testControllerIsTaggedAsOne(string $controller): void
    {
        self::assertTrue(
            is_subclass_of($controller, AbstractController::class)
            || (new ReflectionClass($controller))->getAttributes(AsController::class) !== []
        );
    }
}
