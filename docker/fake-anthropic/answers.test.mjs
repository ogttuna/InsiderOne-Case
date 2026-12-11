import { describe, expect, it } from 'vitest';
import { draftAnswer, segmentAnswer } from './answers.mjs';

const CITIES = ['İstanbul', 'Ankara', 'İzmir', 'Bursa', 'Antalya', 'Eskişehir'];
const ORIGINAL =
    "Son 30 günde sepetine ürün ekleyip alışveriş yapmayan İstanbul'daki kullanıcılara %30 indirim hatırlatması gönder. Samimi ama kısa olsun.";
const REMINDER =
    "İstanbul'daki son 30 günde sepete ürün ekleyip alışveriş yapmayan kullanıcılara %17 indirim ve SEPET17 kodunu hatırlat.";
const city = (equals) => ({ type: 'city', equals });
const activity = (event, happened, within_days) => ({ type: 'activity', event, happened, within_days });
const cart = (name, days) => [city(name), activity('cart_add', true, days), activity('purchase', false, days)];
const segment = (brief, options = {}) => segmentAnswer(brief, { cities: CITIES, ...options });
const drafts = (brief, options = {}) => JSON.parse(draftAnswer(brief, options).text);

describe('bounded brief interpretation', () => {
    it.each([
        [ORIGINAL, cart('İstanbul', 30)],
        [REMINDER, cart('İstanbul', 30)],
        [
            'Lütfen Bursa’daki son 15 günde sepetine ürün ekleyip satın almamış müşterilere %17 indirim hatırlatması gönder. Samimi ve kısa olsun.',
            cart('Bursa', 15),
        ],
        [
            "  SON 14 GÜNDE sepetine ürün ekleyip alışveriş yapmayan ANKARA'DAKİ kullanıcılara ücretsiz kargo hatırlatması gönder.  ",
            cart('Ankara', 14),
        ],
        [
            "Eskişehir'de yaşayan son 9 günde alışveriş yapan kullanıcılara teşekkür mesajı gönder.",
            [city('Eskişehir'), activity('purchase', true, 9)],
        ],
        ['Son 7 günde satın alan müşterilere teşekkür mesajı gönder.', [activity('purchase', true, 7)]],
        [
            "İstanbul'daki son 30 günde sepete ürün ekleyen kullanıcılara indirimsiz sepet hatırlatması gönder.",
            [city('İstanbul'), activity('cart_add', true, 30)],
        ],
        ["İzmir'deki kullanıcılara %12 indirim duyurusu gönder.", [city('İzmir')]],
    ])('interprets %s without defaulting the city, time or purchase polarity', (brief, conditions) => {
        expect(segment(brief)).toEqual({ status: 'ok', rule: { conditions }, unsupported: [], unclear: [] });
    });

    it.each([
        "İstanbul ya da Ankara'daki son 30 günde alışveriş yapmayanlara %30 indirim gönder.",
        `${ORIGINAL} Sadece 30 yaş üstü olsun.`,
        `${ORIGINAL} Sadece kadın müşterilere.`,
        `${ORIGINAL} En az 2 kez sepete eklemiş olsun.`,
        `${ORIGINAL} Sepete ekledikten sonra alışveriş yapmamış olsun.`,
        "İstanbul'daki son 30 günde sepete ekleyen ve son 7 günde alışveriş yapmayanlara %30 indirim gönder.",
        'İstanbul dışındaki son 30 günde alışveriş yapmayanlara %30 indirim gönder.',
        "Adana'daki son 7 günde alışveriş yapanlara teşekkür mesajı gönder.",
        'Son 0 günde alışveriş yapanlara teşekkür mesajı gönder.',
        'Son 366 günde alışveriş yapanlara teşekkür mesajı gönder.',
        `${ORIGINAL} #not-a-known-marker`,
        REMINDER.replace('hatırlat.', 'hatırlatmadan gönder.'),
    ])('does not discard an unsupported condition: %s', (brief) => {
        const answer = segment(brief);
        expect(answer.status).toBe('needs_changes');
        expect(answer.rule).toBeNull();
        expect(answer.unsupported.length + answer.unclear.length).toBeGreaterThan(0);
    });

    it.each([
        '',
        'VIP müşterilere %30 indirim gönder.',
        'Sadık müşterilere bir şeyler gönder.',
        "İstanbul'daki alışveriş yapmayanlara %30 indirim gönder.",
        "İstanbul'daki kullanıcılara indirim gönder.",
    ])('does not guess an undefined audience, period or offer: %s', (brief) => {
        const answer = segment(brief);
        expect(answer.status).toBe('needs_changes');
        expect(answer.rule).toBeNull();
    });

    it('uses the backend city list, including a city outside the demo seed', () => {
        const brief = "Edirne'deki son 7 günde alışveriş yapanlara teşekkür mesajı gönder.";
        expect(segment(brief).status).toBe('needs_changes');
        expect(segment(brief, { cities: ['Edirne'] }).rule.conditions[0]).toEqual(city('Edirne'));
    });
});

describe('draft facts and independent requests', () => {
    it('preserves the explicit offer and coupon in both variants and languages', () => {
        const { a, b } = drafts(REMINDER, { ab: true });
        for (const variant of [a, b]) {
            for (const localized of [variant, variant.en]) {
                expect(localized.sms.text).toMatch(/%17|17%/u);
                expect(localized.sms.text).toContain('SEPET17');
                expect(localized.email.body).toContain('SEPET17');
                expect(JSON.stringify(localized)).not.toMatch(/%30|30%|bugün|today|gece|midnight|https?:/u);
            }
        }
        expect(a.sms.text).not.toBe(b.sms.text);
        expect(a.en.sms.text).not.toBe(b.en.sms.text);
    });

    it.each([
        "Son 30 günde sepetine ürün ekleyip alışveriş yapmayan İstanbul'daki kullanıcılara sepet hatırlatması gönder.",
        'Son 7 günde alışveriş yapan kullanıcılara teşekkür mesajı gönder.',
    ])('does not invent a discount, code, deadline or delivery promise: %s', (brief) => {
        const text = JSON.stringify(drafts(brief, { ab: true }));
        expect(text).not.toMatch(/%|indirim|discount|\boff\b|kod:|code:|bugün|today|yolda|on its way|gece|midnight/iu);
    });

    it('does not reuse or mutate a previous brief across requests', () => {
        const changed = ORIGINAL.replace('İstanbul', 'Bursa').replace(/30/gu, '11');
        const first = segment(ORIGINAL);
        first.rule.conditions[0].equals = 'mutated';
        expect(segment(changed).rule.conditions).toEqual(cart('Bursa', 11));
        expect(segment(ORIGINAL).rule.conditions).toEqual(cart('İstanbul', 30));
        expect(drafts(changed).sms.text).toContain('%11');
        expect(drafts(ORIGINAL).sms.text).toContain('%30');
    });
});

describe('fault markers remain separate from interpretation', () => {
    const brief = ORIGINAL.replace('İstanbul', 'Bursa').replace(/30/gu, '15');
    it('corrects the rule and all four text groups without changing the requested audience or offer', () => {
        expect(segment(`${brief} #repair-rule`).rule.conditions[0]).toHaveProperty('unexpected', true);
        expect(segment(`${brief} #repair-rule`, { repair: 1 }).rule.conditions).toEqual(cart('Bursa', 15));
        expect(drafts(`${brief} #repair-draft`, { ab: true }).b.en.email.body).toBe('');
        const corrected = drafts(`${brief} #repair-draft`, { ab: true, repair: 2 });
        for (const variant of [corrected.a, corrected.b]) {
            for (const localized of [variant, variant.en]) {
                expect(localized.email.body).not.toBe('');
                expect(localized.sms.text).toMatch(/%15|15%/u);
            }
        }
    });

    it.each(['#drop', '#max-tokens'])('retains the incomplete stream marker %s', (marker) => {
        const result = draftAnswer(`${brief} ${marker}`, { ab: true });
        expect(result.ending).toBe(marker === '#drop' ? 'drop' : 'max_tokens');
        expect(JSON.parse(result.text).b.en.sms.text).not.toBe('');
    });
});
