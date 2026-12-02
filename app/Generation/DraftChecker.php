<?php

namespace App\Generation;

use App\Audience\AudienceCounter;
use App\Audience\SegmentRule;
use App\Support\DemoReferenceDate;
use App\Support\TextLength;
use Illuminate\Support\Facades\DB;

/**
 * The backend's final check of a draft against its audience (DECISIONS.md §15):
 *
 * - every variable is a supported one;
 * - the SMS fits in 160 characters and the email subject in 80, measured after each reachable recipient's values
 *   are filled in;
 * - variables whose value is blank for some recipients are reported with a count. That is not an error, and no
 *   fallback text is used.
 */
final class DraftChecker
{
    public const int SMS_LIMIT = 160;

    public const int SUBJECT_LIMIT = 80;

    private const array LABELS = ['sms.text' => 'SMS', 'email.subject' => 'E-posta konusu', 'email.body' => 'E-posta gövdesi'];

    public function check(Draft $draft, SegmentRule $rule): DraftCheck
    {
        $problems = [];

        foreach ($draft->fields() as $field => $text) {
            foreach (MessageTemplate::problems($text) as $problem) {
                $problems[] = self::LABELS[$field].': '.$problem;
            }
        }

        if ($problems !== []) {
            return new DraftCheck($problems);
        }

        $recipients = $rule->applyTo(DB::table('recipients'), DemoReferenceDate::get())
            ->select(['recipients.first_name', 'recipients.last_name', 'recipients.city'])
            ->selectRaw(AudienceCounter::SMS_REACHABLE.' as sms_reachable')
            ->selectRaw(AudienceCounter::EMAIL_REACHABLE.' as email_reachable')
            ->get();

        /** @var list<array<string, string|null>> $sms */
        $sms = [];
        /** @var list<array<string, string|null>> $email */
        $email = [];

        foreach ($recipients as $recipient) {
            $values = ['first_name' => $recipient->first_name, 'last_name' => $recipient->last_name, 'city' => $recipient->city];

            if ((bool) $recipient->sms_reachable) {
                $sms[] = $values;
            }
            if ((bool) $recipient->email_reachable) {
                $email[] = $values;
            }
        }

        $smsLength = self::measure($draft->smsText, $sms, self::SMS_LIMIT);
        $subjectLength = self::measure($draft->emailSubject, $email, self::SUBJECT_LIMIT);

        foreach (['sms.text' => $smsLength, 'email.subject' => $subjectLength] as $field => $length) {
            if ($length['longest'] > $length['limit']) {
                $problems[] = self::overLimit(self::LABELS[$field], $length);
            }
        }

        $missing = [
            ...self::missingValues('sms', [$draft->smsText], $sms),
            ...self::missingValues('email', [$draft->emailSubject, $draft->emailBody], $email),
        ];

        return new DraftCheck($problems, ['sms' => $smsLength, 'email_subject' => $subjectLength], $missing);
    }

    /**
     * The longest rendered text among the recipients, and how many of them exceed the limit. With no recipients
     * the variables count as empty.
     *
     * @param  list<array<string, string|null>>  $recipients
     * @return array{limit: int, longest: int, over: int, recipients: int}
     */
    private static function measure(string $template, array $recipients, int $limit): array
    {
        $longest = TextLength::of(MessageTemplate::render($template, []));
        $over = 0;

        foreach ($recipients as $values) {
            $length = TextLength::of(MessageTemplate::render($template, $values));
            $longest = max($longest, $length);

            if ($length > $limit) {
                $over++;
            }
        }

        return ['limit' => $limit, 'longest' => $longest, 'over' => $over, 'recipients' => count($recipients)];
    }

    /**
     * @param  array{limit: int, longest: int, over: int, recipients: int}  $length
     */
    private static function overLimit(string $label, array $length): string
    {
        if ($length['recipients'] === 0) {
            return "{$label} {$length['longest']} karakter; sınır {$length['limit']}.";
        }

        return "{$label}, değerler yerleşince en fazla {$length['longest']} karakter oluyor (sınır {$length['limit']}); "
            ."{$length['over']} / {$length['recipients']} alıcıda sınırı aşıyor.";
    }

    /**
     * @param  'sms'|'email'  $channel
     * @param  list<string>  $texts
     * @param  list<array<string, string|null>>  $recipients
     * @return list<array{channel: 'sms'|'email', field: string, recipients: int}>
     */
    private static function missingValues(string $channel, array $texts, array $recipients): array
    {
        $variables = array_values(array_unique(array_merge(...array_map(MessageTemplate::variables(...), $texts))));
        $missing = [];

        foreach ($variables as $variable) {
            $blank = count(array_filter(
                $recipients,
                fn (array $values): bool => trim((string) ($values[$variable] ?? '')) === '',
            ));

            if ($blank > 0) {
                $missing[] = ['channel' => $channel, 'field' => $variable, 'recipients' => $blank];
            }
        }

        return $missing;
    }
}
