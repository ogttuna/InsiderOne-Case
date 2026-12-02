<?php

namespace App\Generation;

/**
 * Personalisation variables in message texts: `{{first_name}}`, `{{last_name}}` and `{{city}}`, with optional
 * spaces inside the braces. Any other name, an unclosed `{{` or a stray `}}` is a problem. See DECISIONS.md §15.
 */
final class MessageTemplate
{
    public const array VARIABLES = ['first_name', 'last_name', 'city'];

    private const string TOKEN = '/\{\{(.*?)\}\}/su';

    /**
     * @return list<string> readable problems; empty when the text is valid
     */
    public static function problems(string $text): array
    {
        $problems = [];

        foreach (array_unique(self::tokens($text)) as $name) {
            if (! in_array($name, self::VARIABLES, true)) {
                $problems[] = sprintf(
                    'desteklenmeyen değişken {{%s}}. Kullanılabilenler: {{%s}}.',
                    $name,
                    implode('}}, {{', self::VARIABLES),
                );
            }
        }

        $rest = (string) preg_replace(self::TOKEN, '', $text);

        if (str_contains($rest, '{{') || str_contains($rest, '}}')) {
            $problems[] = "kapanmamış ya da eşi olmayan değişken işareti ('{{' veya '}}').";
        }

        return $problems;
    }

    /**
     * @return list<string> the supported variables the text uses
     */
    public static function variables(string $text): array
    {
        return array_values(array_unique(array_intersect(self::tokens($text), self::VARIABLES)));
    }

    /**
     * Replaces every variable with the recipient's value. A missing value becomes an empty string: no fallback
     * text is invented (DECISIONS.md §15).
     *
     * @param  array<string, string|null>  $values
     */
    public static function render(string $text, array $values): string
    {
        return (string) preg_replace_callback(
            self::TOKEN,
            fn (array $match): string => (string) ($values[trim($match[1])] ?? ''),
            $text,
        );
    }

    /**
     * @return list<string> the trimmed names inside every `{{…}}`
     */
    private static function tokens(string $text): array
    {
        preg_match_all(self::TOKEN, $text, $matches);

        return array_map(trim(...), $matches[1]);
    }
}
