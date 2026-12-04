<?php

namespace App\Audience;

use App\Enums\Language;
use Carbon\CarbonImmutable;

/**
 * Everyone a campaign's rule matches at one moment, with exactly what sending and the messages depend on: who they
 * are, which channels can reach them, the address each reachable channel would use, and the values the variables
 * are filled in with. An address of a channel that cannot reach the person is left out: it changes nothing.
 *
 * `version` is a hash of all of that. Two states with the same version would send the same messages to the same
 * addresses; any difference (someone in or out, a consent, an address, a name, a language) gives another version,
 * even when the counts stay the same. An approval names the version that was reviewed (DECISIONS.md §16).
 *
 * The language (§26) is hashed only when it is not the default: a state computed before languages existed, when
 * everyone got Turkish, keeps its version, and any other language still makes a different one. The stored locale
 * itself is not hashed: two locales of the same language send the same messages.
 *
 * @phpstan-import-type Member from AudienceMembers
 *
 * @phpstan-type StoredMember array{id: int, first_name: string, last_name: string, city: string, phone: string|null, email: string|null, sms_reachable: bool, email_reachable: bool, locale?: string|null, language?: string}
 */
final readonly class AudienceState
{
    /**
     * @param  list<Member>  $members  ordered by id
     */
    private function __construct(
        public array $members,
        public string $version,
        public CarbonImmutable $referenceDate,
    ) {}

    /**
     * @param  list<StoredMember>  $members  as read now, or as stored, possibly before languages existed
     */
    public static function of(array $members, CarbonImmutable $referenceDate): self
    {
        $members = array_map(fn (array $member): array => [
            ...$member,
            'phone' => $member['sms_reachable'] ? $member['phone'] : null,
            'email' => $member['email_reachable'] ? $member['email'] : null,
            'locale' => $member['locale'] ?? null,
            'language' => (Language::tryFrom($member['language'] ?? '') ?? Language::DEFAULT)->value,
        ], $members);
        usort($members, fn (array $a, array $b): int => $a['id'] <=> $b['id']);

        $canonical = json_encode(array_map(fn (array $member): array => [
            $member['id'],
            $member['sms_reachable'],
            $member['email_reachable'],
            $member['phone'],
            $member['email'],
            $member['first_name'],
            $member['last_name'],
            $member['city'],
            ...($member['language'] === Language::DEFAULT->value ? [] : [$member['language']]),
        ], $members), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        return new self($members, hash('sha256', $canonical), $referenceDate);
    }

    public function counts(): AudienceCount
    {
        $sms = count(array_filter($this->members, fn (array $member): bool => $member['sms_reachable']));
        $email = count(array_filter($this->members, fn (array $member): bool => $member['email_reachable']));
        $reachable = count(array_filter(
            $this->members,
            fn (array $member): bool => $member['sms_reachable'] || $member['email_reachable'],
        ));

        return new AudienceCount(count($this->members), $reachable, $sms, $email, $this->referenceDate);
    }

    /**
     * The members who get messages in a language (DECISIONS.md §26).
     *
     * @return list<Member>
     */
    public function membersIn(Language $language): array
    {
        return array_values(array_filter($this->members, fn (array $member): bool => $member['language'] === $language->value));
    }

    /**
     * Reachable people by the language they get, and how many of them get the default language only because their
     * stored locale is blank or not supported.
     *
     * @return array{tr: int, en: int, fallback: int}
     */
    public function languages(): array
    {
        $counts = ['tr' => 0, 'en' => 0, 'fallback' => 0];

        foreach ($this->members as $member) {
            if ($member['sms_reachable'] || $member['email_reachable']) {
                $counts[$member['language']]++;
                $counts['fallback'] += self::isFallback($member) ? 1 : 0;
            }
        }

        return $counts;
    }

    /**
     * A few people to preview the messages with: reachable ones first, taking turns between Turkish speakers,
     * English speakers and people who get Turkish only because of a blank or unsupported locale, so a small sample
     * shows every case the audience has; then everyone else. By id within each.
     *
     * @return list<Member>
     */
    public function sample(int $limit): array
    {
        $kinds = ['tr' => [], 'en' => [], 'fallback' => []];
        $unreachable = [];

        foreach ($this->members as $member) {
            if (! $member['sms_reachable'] && ! $member['email_reachable']) {
                $unreachable[] = $member;
            } else {
                $kinds[self::isFallback($member) ? 'fallback' : $member['language']][] = $member;
            }
        }

        $sample = [];
        $next = ['tr' => 0, 'en' => 0, 'fallback' => 0];

        do {
            $took = false;

            foreach ($kinds as $kind => $members) {
                if (isset($members[$next[$kind]]) && count($sample) < $limit) {
                    $sample[] = $members[$next[$kind]++];
                    $took = true;
                }
            }
        } while ($took && count($sample) < $limit);

        return [...$sample, ...array_slice($unreachable, 0, max(0, $limit - count($sample)))];
    }

    /**
     * Gets the default language only because the stored locale is blank or not a supported language. A state stored
     * before languages existed has no locale: not a fallback.
     *
     * @param  Member  $member
     */
    public static function isFallback(array $member): bool
    {
        return $member['locale'] !== null && Language::fromLocale($member['locale']) === null;
    }
}
