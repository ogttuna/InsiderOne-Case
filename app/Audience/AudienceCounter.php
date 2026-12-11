<?php

namespace App\Audience;

use App\Support\DemoReferenceDate;
use App\Support\TextLength;
use Illuminate\Support\Facades\DB;

/**
 * Counts a rule's audience in one query, with time windows evaluated against the demo reference date.
 */
final class AudienceCounter
{
    /**
     * A channel is reachable with consent and an address that has at least one non-whitespace character: an empty or
     * blank phone or email does not count, and the other channel is judged on its own. Each expression binds
     * TextLength::blankCharacters() so SQL uses the same Unicode blank definition as the application.
     */
    public const string SMS_REACHABLE = "(recipients.sms_consent and btrim(recipients.phone, ?) <> '')";

    public const string EMAIL_REACHABLE = "(recipients.email_consent and btrim(recipients.email, ?) <> '')";

    public function count(SegmentRule $rule): AudienceCount
    {
        $reference = DemoReferenceDate::get();
        $blank = TextLength::blankCharacters();

        $row = $rule->applyTo(DB::table('recipients'), $reference)
            ->selectRaw(sprintf(
                'count(*) as matching, '
                .'count(*) filter (where %1$s or %2$s) as reachable, '
                .'count(*) filter (where %1$s) as sms, '
                .'count(*) filter (where %2$s) as email',
                self::SMS_REACHABLE,
                self::EMAIL_REACHABLE,
            ), [$blank, $blank, $blank, $blank])
            ->first();

        return new AudienceCount(
            matching: (int) ($row->matching ?? 0),
            reachable: (int) ($row->reachable ?? 0),
            sms: (int) ($row->sms ?? 0),
            email: (int) ($row->email ?? 0),
            referenceDate: $reference,
        );
    }
}
