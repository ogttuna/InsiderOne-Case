<?php

namespace App\Support;

use InvalidArgumentException;

/**
 * Informational SMS transport estimate, separate from the case's 160-grapheme acceptance limit.
 * GSM default/extension alphabet, 6-byte concatenation header, no smart encoding or national shift tables.
 * Unicode uses UTF-16 units (the SMS convention labelled UCS-2). Never split an escape or surrogate pair.
 * Measure the exact payload: normalising a recipient's decomposed name here would misrepresent what is sent.
 */
final class SmsSegments
{
    private const string BASIC = "@£\$¥èéùìòÇ\nØø\rÅåΔ_ΦΓΛΩΠΨΣΘΞÆæßÉ !\"#¤%&'()*+,-./0123456789:;<=>?¡ABCDEFGHIJKLMNOPQRSTUVWXYZÄÖÑÜ§¿abcdefghijklmnopqrstuvwxyzäöñüà";

    private const string EXTENDED = "\f^{}\\[~]|€";

    /** @return array{encoding: 'GSM-7'|'UCS-2', units: int, segments: int} */
    public static function measure(string $text): array
    {
        if (! mb_check_encoding($text, 'UTF-8')) {
            throw new InvalidArgumentException('The text is not valid UTF-8.');
        }

        $characters = mb_str_split($text, 1, 'UTF-8');
        $gsm = true;
        foreach ($characters as $character) {
            if (! str_contains(self::BASIC, $character) && ! str_contains(self::EXTENDED, $character)) {
                $gsm = false;
                break;
            }
        }

        $widths = array_map(static fn (string $character): int => $gsm
            ? (str_contains(self::EXTENDED, $character) ? 2 : 1)
            : (mb_ord($character, 'UTF-8') > 0xFFFF ? 2 : 1), $characters);
        $units = array_sum($widths);
        $capacity = $units <= ($gsm ? 160 : 70) ? ($gsm ? 160 : 70) : ($gsm ? 153 : 67);
        $segments = $units === 0 ? 0 : 1;
        $used = 0;
        foreach ($widths as $width) {
            if ($used + $width > $capacity) {
                $segments++;
                $used = 0;
            }
            $used += $width;
        }

        return ['encoding' => $gsm ? 'GSM-7' : 'UCS-2', 'units' => $units, 'segments' => $segments];
    }
}
