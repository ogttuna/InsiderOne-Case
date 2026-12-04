<?php

namespace Tests\Unit;

use App\Audience\AudienceState;
use App\Enums\Language;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A recipient's stored locale and the language their messages are written in (DECISIONS.md §26).
 */
class LanguageTest extends TestCase
{
    #[DataProvider('locales')]
    public function test_a_locale_means_its_primary_language_and_anything_else_means_turkish(?string $locale, Language $language, bool $supported): void
    {
        $this->assertSame($language, Language::forLocale($locale));
        $this->assertSame($supported, Language::fromLocale($locale) !== null);
    }

    /**
     * @return iterable<string, array{string|null, Language, bool}>
     */
    public static function locales(): iterable
    {
        yield 'tr' => ['tr', Language::Tr, true];
        yield 'tr-TR' => ['tr-TR', Language::Tr, true];
        yield 'en' => ['en', Language::En, true];
        yield 'EN' => ['EN', Language::En, true];
        yield 'en-GB' => ['en-GB', Language::En, true];
        yield 'en_US' => ['en_US', Language::En, true];
        yield 'spaces around' => [' en ', Language::En, true];
        yield 'blank' => ['', Language::Tr, false];
        yield 'only spaces' => ['   ', Language::Tr, false];
        yield 'none' => [null, Language::Tr, false];
        yield 'unsupported' => ['de', Language::Tr, false];
        yield 'unsupported with a region' => ['fr-FR', Language::Tr, false];
        yield 'a word, not a code' => ['english', Language::Tr, false];
        yield 'a longer code starting with en' => ['eng', Language::Tr, false];
    }

    public function test_an_audience_of_turkish_speakers_keeps_the_version_it_had_before_languages_existed(): void
    {
        $member = ['id' => 7, 'first_name' => 'Ayşe', 'last_name' => 'Yılmaz', 'city' => 'İstanbul', 'phone' => '+9990000000001',
            'email' => 'k1@example.com', 'sms_reachable' => true, 'email_reachable' => true];
        $date = CarbonImmutable::parse('2026-12-01');
        // The hash as it was computed before Stage 17.
        $before = hash('sha256', (string) json_encode([[7, true, true, '+9990000000001', 'k1@example.com', 'Ayşe', 'Yılmaz', 'İstanbul']], JSON_UNESCAPED_UNICODE));

        $stored = AudienceState::of([$member], $date);
        $now = AudienceState::of([[...$member, 'locale' => 'tr-TR', 'language' => 'tr']], $date);

        $this->assertSame($before, $stored->version);
        $this->assertSame($before, $now->version);
        // Stored before languages existed: read as Turkish, without a locale, and not as a fallback.
        $this->assertSame(['tr', null, false], [$stored->members[0]['language'], $stored->members[0]['locale'], AudienceState::isFallback($stored->members[0])]);

        // Another language is another version; another way of writing the same language is not.
        $english = AudienceState::of([[...$member, 'locale' => 'en-GB', 'language' => 'en']], $date);
        $this->assertNotSame($before, $english->version);
        $this->assertSame($english->version, AudienceState::of([[...$member, 'locale' => 'EN', 'language' => 'en']], $date)->version);
        $this->assertSame($before, AudienceState::of([[...$member, 'locale' => 'de', 'language' => 'tr']], $date)->version);
    }

    public function test_a_small_sample_shows_each_language_and_a_fallback_before_more_of_the_same(): void
    {
        $person = fn (int $id, string $locale, bool $reachable = true): array => [
            'id' => $id, 'first_name' => "K{$id}", 'last_name' => 'X', 'city' => 'İstanbul', 'phone' => null, 'email' => "k{$id}@example.com",
            'sms_reachable' => false, 'email_reachable' => $reachable, 'locale' => $locale, 'language' => Language::forLocale($locale)->value,
        ];
        $state = AudienceState::of([
            $person(1, 'tr'), $person(2, 'tr'), $person(3, 'tr'), $person(4, 'en-GB'), $person(5, 'de'), $person(6, 'en', false),
            $person(7, ''),
        ], CarbonImmutable::parse('2026-12-01'));

        // Turkish, English, fallback in turns; then the rest by id; people nobody can reach last.
        $this->assertSame([1, 4, 5, 2, 7, 3, 6], array_column($state->sample(10), 'id'));
        $this->assertSame([1, 4, 5], array_column($state->sample(3), 'id'));
        $this->assertSame(['tr' => 5, 'en' => 1, 'fallback' => 2], $state->languages());
        $this->assertSame([4, 6], array_column($state->membersIn(Language::En), 'id'));
    }
}
