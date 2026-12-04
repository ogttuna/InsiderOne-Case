<?php

namespace App\Audience;

/**
 * What changed between the audience someone reviewed and the audience now: who joined, who left and whose channels,
 * addresses or message values are different. Counts alone can stay the same while people change.
 *
 * @phpstan-import-type Member from AudienceMembers
 *
 * @phpstan-type Changed array{before: Member, after: Member, fields: list<string>}
 */
final readonly class AudienceChanges
{
    /** The fields that change what is sent, where, or how a message reads (see AudienceState). */
    public const array FIELDS = ['sms_reachable', 'email_reachable', 'phone', 'email', 'first_name', 'last_name', 'city', 'language'];

    /** How many people of each kind a response lists; the totals are always given. */
    public const int LISTED = 20;

    /**
     * @param  list<Member>  $added
     * @param  list<Member>  $removed
     * @param  list<Changed>  $changed
     */
    private function __construct(
        public AudienceState $before,
        public AudienceState $after,
        public array $added,
        public array $removed,
        public array $changed,
    ) {}

    public static function between(AudienceState $before, AudienceState $after): self
    {
        $old = array_column($before->members, null, 'id');
        $new = array_column($after->members, null, 'id');
        $changed = [];

        foreach (array_intersect_key($new, $old) as $id => $member) {
            $fields = array_values(array_filter(self::FIELDS, fn (string $field): bool => $old[$id][$field] !== $member[$field]));

            if ($fields !== []) {
                $changed[] = ['before' => $old[$id], 'after' => $member, 'fields' => $fields];
            }
        }

        return new self(
            $before,
            $after,
            array_values(array_diff_key($new, $old)),
            array_values(array_diff_key($old, $new)),
            $changed,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $list = fn (array $items): array => ['total' => count($items), 'members' => array_slice($items, 0, self::LISTED)];

        return [
            'since' => $this->before->version,
            'version' => $this->after->version,
            'counts' => ['before' => $this->before->counts()->toArray(), 'after' => $this->after->counts()->toArray()],
            'added' => $list($this->added),
            'removed' => $list($this->removed),
            'changed' => $list($this->changed),
        ];
    }
}
