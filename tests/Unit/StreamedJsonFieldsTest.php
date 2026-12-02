<?php

namespace Tests\Unit;

use App\Generation\StreamedJsonFields;
use PHPUnit\Framework\TestCase;

/**
 * While the draft streams, the text shown for each field must equal the field's final value, wherever the chunks
 * are cut: inside an escape sequence, between the two halves of an escaped emoji, or inside a key.
 */
class StreamedJsonFieldsTest extends TestCase
{
    private const array FIELDS = ['sms.text', 'email.subject', 'email.body'];

    /**
     * Escapes on purpose: \" \\ \n, ş (ş), an escaped surrogate pair (🛒), raw emoji, a field that is not
     * watched and a nested array.
     */
    private const string ANSWER = '{"note": "izlenmiyor \"x\"", "sms": {"text": "Merhaba {{first_name}}! \"%30\" '
        .'indirim şimdi 🛒 \\\\ son"}, "tags": ["a", {"text": "b"}], "email": {"subject": "Konu '
        .'👨‍👩‍👧 🇹🇷", "body": "Satır 1\nSatır 2\tç"}}';

    public function test_every_two_chunk_split_gives_the_final_values(): void
    {
        $expected = $this->finalValues();
        $characters = mb_str_split(self::ANSWER);

        for ($cut = 1; $cut < count($characters); $cut++) {
            $reader = new StreamedJsonFields(self::FIELDS);
            $pieces = [
                ...$reader->feed(implode('', array_slice($characters, 0, $cut))),
                ...$reader->feed(implode('', array_slice($characters, $cut))),
            ];

            $this->assertSame($expected, $this->joined($pieces), "cut after character {$cut}");
        }
    }

    public function test_one_character_at_a_time_gives_the_final_values_and_only_valid_utf8(): void
    {
        $reader = new StreamedJsonFields(self::FIELDS);
        $pieces = [];

        foreach (mb_str_split(self::ANSWER) as $character) {
            foreach ($reader->feed($character) as $piece) {
                $this->assertTrue(mb_check_encoding($piece['text'], 'UTF-8'));
                $pieces[] = $piece;
            }
        }

        $this->assertSame($this->finalValues(), $this->joined($pieces));
    }

    /**
     * @return array<string, string>
     */
    private function finalValues(): array
    {
        /** @var array{sms: array{text: string}, email: array{subject: string, body: string}} $data */
        $data = json_decode(self::ANSWER, true, flags: JSON_THROW_ON_ERROR);

        return ['sms.text' => $data['sms']['text'], 'email.subject' => $data['email']['subject'], 'email.body' => $data['email']['body']];
    }

    /**
     * @param  list<array{field: string, text: string}>  $pieces
     * @return array<string, string>
     */
    private function joined(array $pieces): array
    {
        $joined = ['sms.text' => '', 'email.subject' => '', 'email.body' => ''];

        foreach ($pieces as $piece) {
            $joined[$piece['field']] .= $piece['text'];
        }

        return $joined;
    }
}
