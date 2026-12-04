<?php

namespace App\Generation;

use App\Support\TextLength;

/**
 * One language's message texts (DECISIONS.md §15, §26):
 *
 *     {"sms": {"text": "..."}, "email": {"subject": "...", "body": "..."}}
 *
 * A campaign's content has them in every language (Content). Texts are stored in Unicode NFC, the form their length
 * is measured in.
 */
final readonly class Draft
{
    public function __construct(
        public string $smsText,
        public string $emailSubject,
        public string $emailBody,
    ) {}

    /**
     * Texts from any other source (an edit, a preview request), stored in NFC like the model's.
     */
    public static function normalized(string $smsText, string $emailSubject, string $emailBody): self
    {
        return new self(
            TextLength::normalize($smsText),
            TextLength::normalize($emailSubject),
            TextLength::normalize($emailBody),
        );
    }

    /**
     * One language's texts from an answer: its `sms` and `email` objects (Content::fromData).
     *
     * @param  string  $path  where the texts are in the answer ('' at the top), for the problems' field names
     * @param  list<string>  $problems
     */
    public static function fromChannels(mixed $sms, mixed $email, string $path, array &$problems): ?self
    {
        $at = fn (string $key): string => $path === '' ? $key : "{$path}.{$key}";
        $smsOk = ModelJson::hasExactly($sms, $at('sms'), ['text'], $problems)
            && ModelJson::isText($sms['text'], $at('sms.text'), $problems);
        $emailOk = ModelJson::hasExactly($email, $at('email'), ['subject', 'body'], $problems);
        $emailOk = $emailOk && ModelJson::isText($email['subject'], $at('email.subject'), $problems);
        $emailOk = $emailOk && ModelJson::isText($email['body'], $at('email.body'), $problems);

        return $smsOk && $emailOk ? self::normalized($sms['text'], $email['subject'], $email['body']) : null;
    }

    /**
     * @return array{'sms.text': string, 'email.subject': string, 'email.body': string}
     */
    public function fields(): array
    {
        return ['sms.text' => $this->smsText, 'email.subject' => $this->emailSubject, 'email.body' => $this->emailBody];
    }

    /**
     * @return array{sms: array{text: string}, email: array{subject: string, body: string}}
     */
    public function toArray(): array
    {
        return [
            'sms' => ['text' => $this->smsText],
            'email' => ['subject' => $this->emailSubject, 'body' => $this->emailBody],
        ];
    }
}
