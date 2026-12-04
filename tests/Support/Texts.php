<?php

namespace Tests\Support;

use App\Generation\Content;
use App\Generation\Draft;

/**
 * Campaign texts for tests (DECISIONS.md §26): every content has Turkish and English texts.
 */
final class Texts
{
    /**
     * A content whose English texts are the Turkish ones: for tests about something other than language, where
     * everyone gets Turkish and the English texts only have to pass the checks.
     */
    public static function same(Draft $draft): Content
    {
        return new Content($draft, $draft);
    }

    /**
     * A content from its API shape: {"sms", "email", "en": {"sms", "email"}}.
     *
     * @param  array{sms: array{text: string}, email: array{subject: string, body: string}, en: array{sms: array{text: string}, email: array{subject: string, body: string}}}  $texts
     */
    public static function fromArray(array $texts): Content
    {
        $draft = fn (array $one): Draft => Draft::normalized($one['sms']['text'], $one['email']['subject'], $one['email']['body']);

        return new Content($draft($texts), $draft($texts['en']));
    }
}
