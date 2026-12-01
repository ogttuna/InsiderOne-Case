<?php

namespace Tests\Support;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The example brief's rule ("in İstanbul, added to cart in the last 30 days, no purchase in the last 30 days")
 * written directly in SQL, only to check the seed data in Stage 4. The real segment engine comes in Stage 5 (Ö-01).
 */
final class ExampleBriefAudience
{
    /**
     * Per recipient whose `external_ref` starts with the prefix: does the rule match, and is each channel reachable
     * (consent and an address)?
     *
     * @return array<string, array{matches: bool, sms: bool, email: bool}>
     */
    public static function evaluate(CarbonImmutable $reference, string $prefix): array
    {
        $from = $reference->subDays(30)->format('Y-m-d H:i:sP');
        $until = $reference->format('Y-m-d H:i:sP');

        $rows = DB::select(<<<'SQL'
            select r.external_ref,
                   (r.city = 'İstanbul'
                    and exists (select 1 from recipient_events e
                                where e.recipient_id = r.id and e.type = 'cart_add'
                                  and e.occurred_at >= ? and e.occurred_at < ?)
                    and not exists (select 1 from recipient_events e
                                    where e.recipient_id = r.id and e.type = 'purchase'
                                      and e.occurred_at >= ? and e.occurred_at < ?)) as matches,
                   (r.sms_consent and r.phone is not null) as sms,
                   (r.email_consent and r.email is not null) as email
            from recipients r
            where r.external_ref like ?
            order by r.external_ref
            SQL, [$from, $until, $from, $until, $prefix.'%']);

        $audience = [];
        foreach ($rows as $row) {
            $audience[(string) $row->external_ref] = [
                'matches' => (bool) $row->matches,
                'sms' => (bool) $row->sms,
                'email' => (bool) $row->email,
            ];
        }

        return $audience;
    }
}
