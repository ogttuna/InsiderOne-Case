<?php

namespace App\Generation;

use App\Audience\AudienceState;
use App\Enums\Language;
use App\Support\SmsSegments;
use App\Support\TextLength;

/**
 * The backend's final check of a draft against its audience (DECISIONS.md §15, §16). The same check runs on the
 * model's draft, on every edit, in the live preview and again at approval:
 *
 * - no text is blank, and every variable is a supported one;
 * - the SMS fits in 160 characters and the email subject in 80, measured after each reachable recipient's values
 *   are filled in;
 * - variables whose value is blank for some recipients are reported with a count. That is not an error, and no
 *   fallback text is used.
 *
 * Every language's texts are checked (DECISIONS.md §26), each against the people who get that language: English
 * texts with the English speakers, Turkish ones with everyone else. A language nobody gets still has to pass the
 * checks that need no recipient, since the audience may change until approval.
 *
 * @phpstan-import-type Member from \App\Audience\AudienceMembers
 */
final class DraftChecker
{
    public const int SMS_LIMIT = 160;

    public const int SUBJECT_LIMIT = 80;

    public const array LABELS = ['sms.text' => 'SMS', 'email.subject' => 'E-posta konusu', 'email.body' => 'E-posta gövdesi'];

    public function check(Content $content, AudienceState $audience): ContentCheck
    {
        return new ContentCheck(
            self::checkDraft($content->tr, $audience->membersIn(Language::Tr)),
            self::checkDraft($content->en, $audience->membersIn(Language::En)),
        );
    }

    /**
     * @param  list<Member>  $members  the people who get these texts
     */
    private static function checkDraft(Draft $draft, array $members): DraftCheck
    {
        $problems = [];

        foreach ($draft->fields() as $field => $text) {
            if (TextLength::isBlank($text)) {
                $problems[] = ['field' => $field, 'message' => 'boş olamaz.'];
            }

            foreach (MessageTemplate::problems($text) as $problem) {
                $problems[] = ['field' => $field, 'message' => $problem];
            }
        }

        /** @var list<array<string, string|null>> $sms */
        $sms = [];
        /** @var list<array<string, string|null>> $email */
        $email = [];

        foreach ($members as $member) {
            $values = ['first_name' => $member['first_name'], 'last_name' => $member['last_name'], 'city' => $member['city']];

            if ($member['sms_reachable']) {
                $sms[] = $values;
            }
            if ($member['email_reachable']) {
                $email[] = $values;
            }
        }

        $smsLength = self::measure($draft->smsText, $sms, self::SMS_LIMIT);
        $subjectLength = self::measure($draft->emailSubject, $email, self::SUBJECT_LIMIT);
        $smsSegments = ['max' => 0, 'multipart' => 0];
        foreach ($sms as $values) {
            $parts = SmsSegments::measure(MessageTemplate::render($draft->smsText, $values))['segments'];
            $smsSegments['max'] = max($smsSegments['max'], $parts);
            $smsSegments['multipart'] += $parts > 1 ? 1 : 0;
        }

        foreach (['sms.text' => $smsLength, 'email.subject' => $subjectLength] as $field => $length) {
            if ($length['longest'] > $length['limit']) {
                $problems[] = ['field' => $field, 'message' => self::overLimit($length)];
            }
        }

        $missing = [
            ...self::missingValues('sms', [$draft->smsText], $sms),
            ...self::missingValues('email', [$draft->emailSubject, $draft->emailBody], $email),
        ];

        return new DraftCheck($problems, ['sms' => $smsLength, 'email_subject' => $subjectLength], $missing, $smsSegments);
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
    private static function overLimit(array $length): string
    {
        if ($length['recipients'] === 0) {
            return "{$length['longest']} karakter (sınır {$length['limit']}).";
        }

        return "değerler yerleşince en fazla {$length['longest']} karakter oluyor (sınır {$length['limit']}); "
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
                fn (array $values): bool => TextLength::isBlank($values[$variable] ?? null),
            ));

            if ($blank > 0) {
                $missing[] = ['channel' => $channel, 'field' => $variable, 'recipients' => $blank];
            }
        }

        return $missing;
    }
}
