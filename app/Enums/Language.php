<?php

namespace App\Enums;

/**
 * The languages messages are written in (DECISIONS.md §26). Every campaign has its texts in each of them; a person
 * gets the language of their `locale`, and Turkish when it is blank or not one of these.
 */
enum Language: string
{
    case Tr = 'tr';
    case En = 'en';

    /** The language for a blank or unsupported locale. */
    public const self DEFAULT = self::Tr;

    /**
     * The language a recipient's stored locale means. Only the primary language counts, in any case: `en-GB`,
     * `en_US` and `EN` are English, `tr-TR` is Turkish. Anything else, a blank value included, is the default.
     */
    public static function forLocale(?string $locale): self
    {
        return self::fromLocale($locale) ?? self::DEFAULT;
    }

    /** The supported language a locale names; null for a blank or unsupported one. */
    public static function fromLocale(?string $locale): ?self
    {
        $primary = preg_split('/[-_]/', trim((string) $locale), 2);

        return self::tryFrom(strtolower($primary === false ? '' : $primary[0]));
    }

    /** Where this language's texts are in a request, an answer or a check: Turkish at the top, others under a key. */
    public function path(string $field): string
    {
        return $this === self::Tr ? $field : "{$this->value}.{$field}";
    }

    public function label(): string
    {
        return match ($this) {
            self::Tr => 'Türkçe',
            self::En => 'İngilizce',
        };
    }
}
