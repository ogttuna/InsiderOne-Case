<?php

namespace App\Generation;

use App\Enums\Language;

/**
 * A campaign's texts in every language (DECISIONS.md §26): Turkish at the top, English under `en`, each in the
 * shape of a Draft. The same shape everywhere: the model's answer, a revision, an edit, a preview request.
 *
 *     {"sms": {...}, "email": {...}, "en": {"sms": {...}, "email": {...}}}
 *
 * An A/B campaign (§25) has one Content per variant.
 */
final readonly class Content
{
    /** The streamed text fields, in the order the model writes them: Turkish, then English. */
    public const array FIELDS = ['sms.text', 'email.subject', 'email.body', 'en.sms.text', 'en.email.subject', 'en.email.body'];

    /** The same for an A/B answer: variant A's fields, then variant B's. */
    public const array VARIANT_FIELDS = [
        'a.sms.text', 'a.email.subject', 'a.email.body', 'a.en.sms.text', 'a.en.email.subject', 'a.en.email.body',
        'b.sms.text', 'b.email.subject', 'b.email.body', 'b.en.sms.text', 'b.en.email.subject', 'b.en.email.body',
    ];

    public function __construct(
        public Draft $tr,
        public Draft $en,
    ) {}

    public function in(Language $language): Draft
    {
        return match ($language) {
            Language::Tr => $this->tr,
            Language::En => $this->en,
        };
    }

    /**
     * @throws GenerationFailed
     */
    public static function fromModelText(string $text): self
    {
        $data = ModelJson::decodeObject($text, 'content');
        $problems = [];
        $content = self::fromData($data, '', $problems);

        if ($content !== null && $problems === []) {
            return $content;
        }

        throw GenerationFailed::invalidOutput('content', $problems);
    }

    /**
     * The answer for an A/B campaign (DECISIONS.md §25): two contents, each in the shape above, checked alike.
     *
     *     {"a": {"sms": {...}, "email": {...}, "en": {...}}, "b": {...}}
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
     * @param  string  $path  where the content is in the answer ('' at the top), for the problems' field names
     * @param  list<string>  $problems
     */
    private static function fromData(mixed $data, string $path, array &$problems): ?self
    {
        $at = fn (string $key): string => $path === '' ? $key : "{$path}.{$key}";

        if (! ModelJson::hasExactly($data, $path, ['sms', 'email', 'en'], $problems)) {
            return null;
        }

        $tr = Draft::fromChannels($data['sms'], $data['email'], $path, $problems);
        $en = ModelJson::hasExactly($data['en'], $at('en'), ['sms', 'email'], $problems)
            ? Draft::fromChannels($data['en']['sms'], $data['en']['email'], $at('en'), $problems)
            : null;

        return $tr !== null && $en !== null ? new self($tr, $en) : null;
    }

    /**
     * @return array{sms: array{text: string}, email: array{subject: string, body: string}, en: array{sms: array{text: string}, email: array{subject: string, body: string}}}
     */
    public function toArray(): array
    {
        return [...$this->tr->toArray(), 'en' => $this->en->toArray()];
    }
}
