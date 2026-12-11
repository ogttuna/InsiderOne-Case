/** SMS transport estimate, not the 160-grapheme validation rule. Shared cases: tests/Fixtures/sms-segments.json. */
export interface SmsTransport {
    encoding: 'GSM-7' | 'UCS-2';
    units: number;
    segments: number;
}

const BASIC =
    '@£$¥èéùìòÇ\nØø\rÅåΔ_ΦΓΛΩΠΨΣΘΞÆæßÉ !"#¤%&\'()*+,-./0123456789:;<=>?¡ABCDEFGHIJKLMNOPQRSTUVWXYZÄÖÑÜ§¿abcdefghijklmnopqrstuvwxyzäöñüà';
const EXTENDED = '\f^{}\\[~]|€';

/** Measure the exact text, including unnormalised personalisation values. No transliteration or smart encoding. */
export function smsSegments(text: string): SmsTransport {
    const characters = [...text];
    const gsm = characters.every((character) => BASIC.includes(character) || EXTENDED.includes(character));
    const widths = characters.map((character) => (gsm ? (EXTENDED.includes(character) ? 2 : 1) : character.length));
    const units = widths.reduce((sum, width) => sum + width, 0);
    const capacity = units <= (gsm ? 160 : 70) ? (gsm ? 160 : 70) : gsm ? 153 : 67;
    let segments = units === 0 ? 0 : 1;
    let used = 0;
    for (const width of widths) {
        // A GSM escape sequence or a UTF-16 surrogate pair must fit in the same part.
        if (used + width > capacity) {
            segments++;
            used = 0;
        }
        used += width;
    }
    return { encoding: gsm ? 'GSM-7' : 'UCS-2', units, segments };
}
