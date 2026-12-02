<?php

namespace App\Audience;

use Carbon\CarbonImmutable;

/**
 * Everyone a campaign's rule matches at one moment, with exactly what sending and the messages depend on: who they
 * are, which channels can reach them, the address each reachable channel would use, and the values the variables
 * are filled in with. An address of a channel that cannot reach the person is left out: it changes nothing.
 *
 * `version` is a hash of all of that. Two states with the same version would send the same messages to the same
 * addresses; any difference (someone in or out, a consent, an address, a name) gives another version, even when the
 * counts stay the same. An approval names the version that was reviewed (DECISIONS.md §16).
 *
 * @phpstan-import-type Member from AudienceMembers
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
     * @param  list<Member>  $members
     */
    public static function of(array $members, CarbonImmutable $referenceDate): self
    {
        $members = array_map(fn (array $member): array => [
            ...$member,
            'phone' => $member['sms_reachable'] ? $member['phone'] : null,
            'email' => $member['email_reachable'] ? $member['email'] : null,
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
     * A few people to preview the messages with: reachable ones first, then by id.
     *
     * @return list<Member>
     */
    public function sample(int $limit): array
    {
        $members = $this->members;
        usort($members, fn (array $a, array $b): int => [! ($a['sms_reachable'] || $a['email_reachable']), $a['id']]
            <=> [! ($b['sms_reachable'] || $b['email_reachable']), $b['id']]);

        return array_slice($members, 0, $limit);
    }
}
