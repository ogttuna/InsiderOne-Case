// Deterministic brief-driven mock at the same SDK/HTTP boundary as the real model.
// Supported phrases and intentional fault markers are documented in README.md.
import { interpretBrief, writeDraft } from './brief.mjs';

export const MARKERS = [
    '#invalid-rule',
    '#invalid-draft',
    '#unknown-variable',
    '#too-long',
    '#max-tokens',
    '#drop',
    '#slow-audience',
    '#repair-rule',
    '#repair-draft',
];

export function parseBrief(text) {
    const markers = MARKERS.filter((marker) => text.includes(marker));
    let brief = text;
    for (const marker of markers) brief = brief.replaceAll(marker, ' ');
    return { original: brief.normalize('NFC').replace(/\s+/gu, ' ').trim(), markers };
}

export function segmentAnswer(text, { repair = 0, cities } = {}) {
    const { original, markers } = parseBrief(text);
    const { segment } = interpretBrief(original, { cities });
    if (segment.status !== 'ok') return segment;
    if (markers.includes('#invalid-rule')) segment.rule.conditions.push({ type: 'age', greater_than: 30 });
    if (markers.includes('#repair-rule') && repair === 0) segment.rule.conditions[0].unexpected = true;
    return segment;
}

const EMPTY = {
    sms: { text: '' },
    email: { subject: '', body: '' },
    en: { sms: { text: '' }, email: { subject: '', body: '' } },
};

// Returns the draft answer and how its stream should end: 'complete', 'max_tokens' or 'drop'. With `ab`, the answer
// has variants A and B.
export function draftAnswer(text, { ab = false, repair = 0, cities } = {}) {
    const { original, markers } = parseBrief(text);
    const { segment, offer } = interpretBrief(original, { cities });
    const draft = segment.status === 'ok' ? writeDraft(offer) : structuredClone(EMPTY);

    if (markers.includes('#invalid-draft')) delete draft.email.body;
    if (markers.includes('#unknown-variable')) draft.sms.text += ' Kodun: {{discount_code}}';
    if (markers.includes('#too-long')) {
        draft.sms.text =
            'Merhaba {{first_name}} {{last_name}}! Sepetine eklediğin ürünler hâlâ seni bekliyor 🛒 Bugüne özel ' +
            'indirimle siparişini şimdi tamamla; fırsat gece yarısı bitiyor, kaçırma!!';
    }

    const ending = markers.includes('#drop') ? 'drop' : markers.includes('#max-tokens') ? 'max_tokens' : 'complete';

    const answer = ab
        ? { a: draft, b: segment.status === 'ok' ? writeDraft(offer, true) : structuredClone(EMPTY) }
        : draft;

    if (markers.includes('#repair-draft') && repair === 0) {
        for (const variant of ab ? [answer.a, answer.b] : [answer]) {
            for (const localized of [variant, variant.en]) {
                localized.sms.text = 'Geçersiz taslak SMS';
                localized.email.subject = 'Geçersiz taslak konu';
                localized.email.body = 'Geçersiz taslak gövde';
            }
        }
        (ab ? answer.b : answer).en.email.body = '';
    }

    return { text: JSON.stringify(answer, null, 2), ending };
}
