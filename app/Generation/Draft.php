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

    public function __construct(
        public string $smsText,
        public string $emailSubject,
        public string $emailBody,
    ) {}

    /**
     * @throws GenerationFailed
     */
    public static function fromModelText(string $text): self
    {
        $data = ModelJson::decodeObject($text, 'content');
        $problems = [];

        if (ModelJson::keysMatch($data, '', ['sms', 'email'], $problems)) {
            $sms = $data['sms'];
            $email = $data['email'];
            $smsOk = ModelJson::hasExactly($sms, 'sms', ['text'], $problems)
                && ModelJson::isText($sms['text'], 'sms.text', $problems);
            $emailOk = ModelJson::hasExactly($email, 'email', ['subject', 'body'], $problems);
            $emailOk = $emailOk && ModelJson::isText($email['subject'], 'email.subject', $problems);
            $emailOk = $emailOk && ModelJson::isText($email['body'], 'email.body', $problems);

            if ($smsOk && $emailOk && $problems === []) {
                /** @var array{sms: array{text: string}, email: array{subject: string, body: string}} $data */
                return new self(
                    TextLength::normalize($data['sms']['text']),
                    TextLength::normalize($data['email']['subject']),
                    TextLength::normalize($data['email']['body']),
                );
            }
        }

        throw GenerationFailed::invalidOutput('content', $problems);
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
