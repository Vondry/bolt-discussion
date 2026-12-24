<?php

declare(strict_types=1);

namespace Bolt\Discussion\Tests\Service;

use Bolt\Discussion\Service\CountLabel;
use Bolt\Discussion\Tests\Support\TestApp;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Contracts\Translation\TranslatorInterface;

class CountLabelTest extends TestCase
{
    /**
     * @return iterable<string, array{string, int, string, string}>
     */
    public static function counts(): iterable
    {
        yield 'en 1' => ['en', 1, '1 reply', '1 comment'];
        yield 'en 2' => ['en', 2, '2 replies', '2 comments'];
        yield 'cs 1' => ['cs', 1, '1 odpověď', '1 komentář'];
        yield 'cs 3' => ['cs', 3, '3 odpovědi', '3 komentáře'];
        yield 'cs 5' => ['cs', 5, '5 odpovědí', '5 komentářů'];
    }

    #[DataProvider('counts')]
    public function testPluralFormsOfTheLanguage(string $locale, int $count, string $replies, string $comments): void
    {
        $translator = (new TestApp())->translator;
        $translator->setLocale($locale);
        $label = new CountLabel($translator);

        self::assertSame($locale, $label->locale());
        self::assertSame($replies, $label->replies($count));
        self::assertSame($comments, $label->comments($count));
    }

    public function testOnlyTheFormsOfTheLanguageAreListed(): void
    {
        $translator = (new TestApp())->translator;

        self::assertSame(['one', 'other'], array_keys((new CountLabel($translator))->forms('reply_count')));
        $translator->setLocale('cs');
        self::assertSame(['one', 'few', 'other'], array_keys((new CountLabel($translator))->forms('reply_count')));
    }

    public function testTranslatorWithoutCatalogue(): void
    {
        $label = new CountLabel(self::createStub(TranslatorInterface::class));

        self::assertSame('en', $label->locale());
        self::assertSame([], $label->forms('reply_count'));
        self::assertSame('1 replies', $label->replies(1));
        self::assertSame('2 comments', $label->comments(2));
    }
}
