<?php

namespace App\Audience;

use App\Enums\Language;
use App\Support\DemoReferenceDate;
use App\Support\TextLength;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * The people a rule matches, with the values a message can use and whether each channel can reach them. A missing
 * address makes a reachability expression NULL rather than false; it is read as false.
 *
 * `locale` is the recipient's stored value as it is; `language` the language their messages are written in
 * (DECISIONS.md §26). A state stored before languages existed has neither: AudienceState reads it as Turkish.
 *
 * @phpstan-type Member array{id: int, first_name: string, last_name: string, city: string, phone: string|null, email: string|null, sms_reachable: bool, email_reachable: bool, locale: string|null, language: 'tr'|'en'}
 */
final class AudienceMembers
{
    private function query(SegmentRule $rule, CarbonImmutable $reference): Builder
    {
        return $rule->applyTo(DB::table('recipients'), $reference)
            ->select([
                'recipients.id',
                'recipients.first_name',
                'recipients.last_name',
                'recipients.city',
                'recipients.phone',
                'recipients.email',
                'recipients.locale',
            ])
            ->selectRaw(AudienceCounter::SMS_REACHABLE.' as sms_reachable', [TextLength::blankCharacters()])
            ->selectRaw(AudienceCounter::EMAIL_REACHABLE.' as email_reachable', [TextLength::blankCharacters()]);
    }

    /**
     * Everyone the rule matches now (DECISIONS.md §16).
     */
    public function state(SegmentRule $rule): AudienceState
    {
        $reference = DemoReferenceDate::get();
        $rows = $this->query($rule, $reference)->orderBy('recipients.id')->get();

        return AudienceState::of(array_values($rows->map(self::member(...))->all()), $reference);
    }

    /**
     * @return Member
     */
    private static function member(stdClass $row): array
    {
        return [
            'id' => (int) $row->id,
            'first_name' => (string) $row->first_name,
            'last_name' => (string) $row->last_name,
            'city' => (string) $row->city,
            'phone' => $row->phone === null ? null : (string) $row->phone,
            'email' => $row->email === null ? null : (string) $row->email,
            'sms_reachable' => (bool) $row->sms_reachable,
            'email_reachable' => (bool) $row->email_reachable,
            'locale' => (string) $row->locale,
            'language' => Language::forLocale((string) $row->locale)->value,
        ];
    }
}
