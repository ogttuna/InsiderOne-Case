<?php

namespace App\Delivery;

use App\Audience\AudienceState;
use App\Enums\Language;

/**
 * Which variant each person of an A/B campaign gets (DECISIONS.md §25). Person by person, never message by message:
 * whoever is reached on both channels gets the same variant on both.
 *
 * Only people who get a message are split. They are grouped by the channels that reach them (both, email only, SMS
 * only) and, within those, by their language (§26); each group is put in an order fixed by a hash of the campaign
 * and the person, and the people are dealt A, B, A, B… across the groups in turn. So the two halves differ by at
 * most one person, on each channel by at most two, and within each language by at most three; the order does not
 * follow ids (signup order, seeding order) and differs from campaign to campaign. With one language this is the
 * split it was before languages existed.
 *
 * The result depends only on the campaign id and the audience. It is computed once, at approval, from the approved
 * audience, and stored on every message with its text (DeliveryScheduler): nothing computes it again, so retries
 * and restarts send the same variant. Before approval the same function tells the review screen who would get what.
 */
final class VariantSplit
{
    /**
     * @return array<int, 'a'|'b'> recipient id => variant, for every member reachable on some channel
     */
    public static function assign(int $campaignId, AudienceState $audience): array
    {
        /** @var array<int, array<string, list<int>>> $byChannels channels bitmask (1 SMS, 2 email) => language => recipient ids */
        $byChannels = [];

        foreach ($audience->members as $member) {
            $channels = ($member['sms_reachable'] && $member['phone'] !== null ? 1 : 0)
                | ($member['email_reachable'] && $member['email'] !== null ? 2 : 0);

            if ($channels !== 0) {
                $byChannels[$channels][$member['language']][] = $member['id'];
            }
        }

        // Both channels first, then email only, then SMS only, and the languages in a fixed order within each: a
        // fixed order, whatever order the members came in.
        krsort($byChannels);
        $groups = [];

        foreach ($byChannels as $byLanguage) {
            foreach (Language::cases() as $language) {
                if (isset($byLanguage[$language->value])) {
                    $groups[] = $byLanguage[$language->value];
                }
            }
        }

        /** @var array<int, 'a'|'b'> $assignment */
        $assignment = [];
        $dealt = 0;

        foreach ($groups as $ids) {
            // strcmp, not <=>: a hex digest of digits and one 'e' would be compared as a number.
            usort($ids, fn (int $a, int $b): int => strcmp(self::rank($campaignId, $a), self::rank($campaignId, $b)) ?: $a <=> $b);

            foreach ($ids as $id) {
                $assignment[$id] = $dealt++ % 2 === 0 ? 'a' : 'b';
            }
        }

        return $assignment;
    }

    /**
     * Per variant: how many people, and how many of them each channel reaches.
     *
     * @param  array<int, 'a'|'b'>  $assignment
     * @return array{a: array{people: int, sms: int, email: int}, b: array{people: int, sms: int, email: int}}
     */
    public static function counts(array $assignment, AudienceState $audience): array
    {
        $counts = ['a' => ['people' => 0, 'sms' => 0, 'email' => 0], 'b' => ['people' => 0, 'sms' => 0, 'email' => 0]];

        foreach ($audience->members as $member) {
            $variant = $assignment[$member['id']] ?? null;

            if ($variant !== null) {
                $counts[$variant]['people']++;
                $counts[$variant]['sms'] += $member['sms_reachable'] && $member['phone'] !== null ? 1 : 0;
                $counts[$variant]['email'] += $member['email_reachable'] && $member['email'] !== null ? 1 : 0;
            }
        }

        return $counts;
    }

    private static function rank(int $campaignId, int $recipientId): string
    {
        return hash('sha256', "{$campaignId}:{$recipientId}");
    }
}
