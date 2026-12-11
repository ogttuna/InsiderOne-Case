<?php

namespace App\Generation;

/**
 * DraftChecker's outcome for one language's texts (ContentCheck has every language). With problems the texts are
 * invalid; missing values are only reported.
 *
 * @phpstan-type Length array{limit: int, longest: int, over: int, recipients: int}
 * @phpstan-type Problem array{field: string, message: string}
 * @phpstan-type MissingValue array{channel: 'sms'|'email', field: string, recipients: int}
 */
final readonly class DraftCheck
{
    /**
     * @param  list<Problem>  $problems  each tied to a draft field (`sms.text`, `email.subject`, `email.body`)
     * @param  array{sms: Length, email_subject: Length}  $lengths
     * @param  list<MissingValue>  $missingValues
     * @param  array{max: int, multipart: int}  $smsSegments  estimates after personalisation, SMS-reachable people only
     */
    public function __construct(
        public array $problems,
        public array $lengths,
        public array $missingValues,
        public array $smsSegments,
    ) {}

    public function isValid(): bool
    {
        return $this->problems === [];
    }
}
