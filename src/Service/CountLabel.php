<?php

declare(strict_types=1);

namespace Bolt\Discussion\Service;

use MessageFormatter;
use Symfony\Component\Translation\TranslatorBagInterface;
use Symfony\Contracts\Translation\LocaleAwareInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Counts in words ("3 replies"), with the plural forms of the current language.
 */
class CountLabel
{
    private const DOMAIN = 'bolt_discussion';

    public function __construct(
        private readonly TranslatorInterface $translator,
    ) {
    }

    public function locale(): string
    {
        return $this->translator instanceof LocaleAwareInterface ? $this->translator->getLocale() : 'en';
    }

    /**
     * The CLDR plural forms (one/few/many/other) of a translation key, taken only for the
     * categories the language defines (Czech has no "many", etc.). Reading the catalogue rather
     * than probing each key with trans() avoids flagging the absent categories as missing
     * translations.
     *
     * @return array<string, string>
     */
    public function forms(string $key): array
    {
        if (! $this->translator instanceof TranslatorBagInterface) {
            return [];
        }

        $messages = $this->translator->getCatalogue($this->locale())->all(self::DOMAIN);

        $forms = [];
        foreach (['one', 'few', 'many', 'other'] as $category) {
            $message = $messages[$key . '.' . $category] ?? null;
            if (is_string($message)) {
                $forms[$category] = $message;
            }
        }

        return $forms;
    }

    public function replies(int $count): string
    {
        return $this->label($count, 'reply_count', '%count% replies');
    }

    public function comments(int $count): string
    {
        return $this->label($count, 'comment_count', '%count% comments');
    }

    /**
     * Picks the form for $count by the language's CLDR rules (Czech: 1 → one, 2-4 → few,
     * 5+ → other).
     */
    private function label(int $count, string $key, string $fallback): string
    {
        $category = $count === 1 ? 'one' : 'other';
        if (class_exists(MessageFormatter::class)) {
            $selected = MessageFormatter::formatMessage(
                $this->locale(),
                '{count, plural, one {one} few {few} many {many} other {other}}',
                ['count' => $count]
            );
            if (is_string($selected)) {
                $category = $selected;
            }
        }

        $forms = $this->forms($key);

        return str_replace('%count%', (string) $count, $forms[$category] ?? $forms['other'] ?? $fallback);
    }
}
