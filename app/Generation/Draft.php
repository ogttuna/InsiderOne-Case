<?php

namespace App\Generation;

use App\Support\TextLength;

/**
 * The model's answer to the content question (second call), after strict parsing:
 *
 *     {"sms": {"text": "..."}, "email": {"subject": "...", "body": "..."}}
 *
 * Texts are stored in Unicode NFC, the form their length is measured in.
 */
final readonly class Draft
{
    /** The streamed text fields, in the order the model writes them. */
    public const array FIELDS = ['sms.text', 'email.subject', 'email.body'];

    /** The same for an A/B answer: variant A's fields, then variant B's. */
    public const array VARIANT_FIELDS = ['a.sms.text', 'a.email.subject', 'a.email.body', 'b.sms.text', 'b.email.subject', 'b.email.body'];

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
     * @throws GenerationFailed
     */
    public static function fromModelText(string $text): self
    {
        $data = ModelJson::decodeObject($text, 'content');
        $problems = [];
        $draft = self::fromData($data, '', $problems);

        if ($draft !== null && $problems === []) {
            return $draft;
        }

        throw GenerationFailed::invalidOutput('content', $problems);
    }

    /**
     * The answer for an A/B campaign (DECISIONS.md §25): two drafts, each in the shape above, checked alike.
     *
     *     {"a": {"sms": {...}, "email": {...}}, "b": {"sms": {...}, "email": {...}}}
     *
     * @return array{self, self} variants A and B
     *
     * @throws GenerationFailed
     */
    public static function variantsFromModelText(string $text): array
    {
        $data = ModelJson::decodeObject($text, 'content');
        $problems = [];

        if (ModelJson::keysMatch($data, '', ['a', 'b'], $problems)) {
            $a = self::fromData($data['a'], 'a', $problems);
            $b = self::fromData($data['b'], 'b', $problems);

            if ($a !== null && $b !== null && $problems === []) {
                return [$a, $b];
            }
        }

        throw GenerationFailed::invalidOutput('content', $problems);
    }

    /**
     * @param  string  $path  where the draft is in the answer ('' at the top), for the problems' field names
     * @param  list<string>  $problems
     */
    private static function fromData(mixed $data, string $path, array &$problems): ?self
    {
        $at = fn (string $key): string => $path === '' ? $key : "{$path}.{$key}";

        if (! ModelJson::hasExactly($data, $path, ['sms', 'email'], $problems)) {
            return null;
        }

        $sms = $data['sms'];
        $email = $data['email'];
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
