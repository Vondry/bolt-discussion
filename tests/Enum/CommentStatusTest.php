<?php

declare(strict_types=1);

namespace Bolt\Discussion\Tests\Enum;

use Bolt\Discussion\Enum\CommentStatus;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class CommentStatusTest extends TestCase
{
    public function testOnlyPublishedIsPubliclyVisible(): void
    {
        self::assertSame([CommentStatus::Published], CommentStatus::publicStatuses());
        self::assertNotContains(CommentStatus::Pending, CommentStatus::publicStatuses());
        self::assertNotContains(CommentStatus::Spam, CommentStatus::publicStatuses());
        self::assertNotContains(CommentStatus::Deleted, CommentStatus::publicStatuses());
    }

    /**
     * @return iterable<string, array{CommentStatus, string, string}>
     */
    public static function storedValues(): iterable
    {
        yield 'published' => [CommentStatus::Published, 'published', 'Published'];
        yield 'pending' => [CommentStatus::Pending, 'pending', 'Pending'];
        yield 'spam' => [CommentStatus::Spam, 'spam', 'Spam'];
        yield 'deleted' => [CommentStatus::Deleted, 'deleted', 'Deleted'];
    }

    /**
     * The values are in the databases of the sites, so they must not change.
     */
    #[DataProvider('storedValues')]
    public function testBackedValues(CommentStatus $status, string $value, string $label): void
    {
        self::assertSame($value, $status->value);
        self::assertSame($label, $status->label());
    }
}
