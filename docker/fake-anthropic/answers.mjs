// What the fake Claude service answers (DECISIONS.md §15, §20), in the same shape the real model is asked for. It
// recognises a few example briefs by exact text (case and spacing ignored) and says plainly that it does not
// support anything else. There is deliberately no language
// understanding: an example with one extra word is no longer recognised, so no condition can be silently dropped.
//
// Every draft is in Turkish and English (DECISIONS.md §26): the Turkish texts at the top, the English ones under
// `en`. For an A/B campaign (DECISIONS.md §25) the drafts answer has two variants: the example's draft as A, its
// `variantB` as B. The markers below change variant A's Turkish texts.
//
// Markers appended to a recognised brief make the next answer go wrong (or slow) on purpose, for checks:
//   #invalid-rule       the audience rule has an unsupported condition (the backend rejects it, no content call)
//   #invalid-draft      the draft JSON misses email.body
//   #unknown-variable   the SMS uses {{discount_code}}
//   #too-long           the SMS exceeds 160 characters once names are filled in
//   #max-tokens         the draft stream ends with stop_reason "max_tokens"
//   #drop               the draft stream's connection is closed halfway
//   #slow-audience      the audience answer comes after 3 s instead of 0.4 s (time to leave the page meanwhile)

export const MARKERS = [
    '#invalid-rule',
    '#invalid-draft',
    '#unknown-variable',
    '#too-long',
    '#max-tokens',
    '#drop',
    '#slow-audience',
];

// The audience answer always has the same four fields (App\Generation\SegmentAnswer).
const usable = (conditions) => ({ status: 'ok', rule: { conditions }, unsupported: [], unclear: [] });
const needsChanges = ({ unsupported = [], unclear = [] }) => ({ status: 'needs_changes', rule: null, unsupported, unclear });

const cartAbandoners = (city, days) =>
    usable([
        { type: 'city', equals: city },
        { type: 'activity', event: 'cart_add', happened: true, within_days: days },
        { type: 'activity', event: 'purchase', happened: false, within_days: days },
    ]);

export const EXAMPLES = [
    {
        brief:
            "Son 30 günde sepetine ürün ekleyip alışveriş yapmayan İstanbul'daki kullanıcılara %30 indirim hatırlatması " +
            'gönder. Samimi ama kısa olsun.',
        segment: cartAbandoners('İstanbul', 30),
        draft: {
            sms: {
                text: 'Merhaba {{first_name}}! Sepetindeki ürünler seni bekliyor 🛒 %30 indirimle siparişini bugün tamamla.',
            },
            email: {
                subject: '{{first_name}}, sepetin seni bekliyor: %30 indirim!',
                body:
                    'Merhaba {{first_name}},\n\nSepetine eklediğin ürünler hâlâ seni bekliyor. ' +
                    "İstanbul'daki müşterilerimize özel %30 indirimle siparişini bugün tamamlayabilirsin.\n\n" +
                    'Keyifli alışverişler!',
            },
            en: {
                sms: { text: 'Hi {{first_name}}! The items in your cart are waiting 🛒 Complete your order today with 30% off.' },
                email: {
                    subject: '{{first_name}}, your cart is waiting: 30% off!',
                    body:
                        'Hi {{first_name}},\n\nThe items you added to your cart are still waiting for you. Complete ' +
                        'your order today with 30% off, just for our customers in Istanbul.\n\nHappy shopping!',
                },
            },
        },
        variantB: {
            sms: {
                text: '{{first_name}}, %30 indirim sepetindeki ürünler için ayrıldı ⏰ Fırsatı kaçırmadan siparişini tamamla.',
            },
            email: {
                subject: 'Sepetindeki ürünlere özel %30 indirim',
                body:
                    'Merhaba {{first_name}},\n\nSepetinde bıraktığın ürünler için %30 indirim tanımladık. ' +
                    "İstanbul'daki müşterilerimize özel bu fırsatla siparişini şimdi tamamlayabilirsin.\n\n" +
                    'Görüşmek üzere!',
            },
            en: {
                sms: { text: "{{first_name}}, 30% off is set aside for the items in your cart ⏰ Complete your order before it's gone." },
                email: {
                    subject: '30% off the items in your cart',
                    body:
                        'Hi {{first_name}},\n\nWe have taken 30% off the items you left in your cart. Complete your ' +
                        'order now with this offer for our customers in Istanbul.\n\nSee you soon!',
                },
            },
        },
    },
    {
        brief:
            "Son 14 günde sepetine ürün ekleyip alışveriş yapmayan Ankara'daki kullanıcılara ücretsiz kargo " +
            'hatırlatması gönder.',
        segment: cartAbandoners('Ankara', 14),
        draft: {
            sms: {
                text: '{{first_name}}, sepetindeki ürünlerde kargo bizden! 📦 Siparişini tamamla, ücretsiz kargoyla gelsin.',
            },
            email: {
                subject: 'Sepetindeki ürünlerde kargo bedava, {{first_name}}',
                body:
                    'Merhaba {{first_name}} {{last_name}},\n\nSepetinde seni bekleyen ürünler var. {{city}} ' +
                    'adresine ücretsiz kargo ile göndermek için siparişini tamamlaman yeterli.\n\nGörüşmek üzere!',
            },
            en: {
                sms: { text: '{{first_name}}, shipping is on us for the items in your cart! 📦 Complete your order and get free delivery.' },
                email: {
                    subject: 'Free shipping on the items in your cart, {{first_name}}',
                    body:
                        'Hi {{first_name}} {{last_name}},\n\nThere are items waiting in your cart. Complete your ' +
                        'order to have them shipped free to {{city}}.\n\nSee you soon!',
                },
            },
        },
        variantB: {
            sms: { text: 'Ücretsiz kargo fırsatı! 🚚 {{first_name}}, sepetindeki ürünler {{city}} adresine kargo ücreti olmadan gelsin.' },
            email: {
                subject: '{{first_name}}, kargo ücreti bizden 🚚',
                body:
                    'Merhaba {{first_name}},\n\nSepetindeki ürünleri unutmadık. Siparişini şimdi tamamlarsan kargo ' +
                    'ücretini biz ödüyoruz.\n\nİyi alışverişler!',
            },
            en: {
                sms: { text: 'Free shipping! 🚚 {{first_name}}, get the items in your cart delivered to {{city}} at no shipping cost.' },
                email: {
                    subject: '{{first_name}}, shipping is on us 🚚',
                    body:
                        "Hi {{first_name}},\n\nWe haven't forgotten the items in your cart. Complete your order now " +
                        'and we will pay for the shipping.\n\nHappy shopping!',
                },
            },
        },
    },
    {
        brief: 'Son 7 günde alışveriş yapan kullanıcılara teşekkür mesajı gönder.',
        segment: usable([{ type: 'activity', event: 'purchase', happened: true, within_days: 7 }]),
        draft: {
            sms: { text: 'Teşekkürler {{first_name}}! 💙 Bizi tercih ettiğin için mutluyuz. Siparişin yolda.' },
            email: {
                subject: 'Alışverişin için teşekkürler, {{first_name}} 💙',
                body:
                    'Merhaba {{first_name}},\n\nSon alışverişin için teşekkür ederiz. Siparişinle ilgili bir ' +
                    'sorunda bize her zaman yazabilirsin.\n\nSevgiler!',
            },
            en: {
                sms: { text: 'Thank you {{first_name}}! 💙 We are glad you chose us. Your order is on its way.' },
                email: {
                    subject: 'Thanks for your order, {{first_name}} 💙',
                    body:
                        'Hi {{first_name}},\n\nThank you for your recent order. If anything about it is not right, ' +
                        'you can always write to us.\n\nBest wishes!',
                },
            },
        },
        variantB: {
            sms: { text: '{{first_name}}, alışverişin için çok teşekkür ederiz! 🙏 Siparişinle ilgili her konuda yanındayız.' },
            email: {
                subject: 'Teşekkürler {{first_name}}, iyi ki varsın',
                body:
                    'Merhaba {{first_name}},\n\nBizi tercih ettiğin için teşekkür ederiz. Siparişinle ilgili bir ' +
                    'sorunda bize yazman yeterli.\n\nSevgiler!',
            },
            en: {
                sms: { text: '{{first_name}}, thank you so much for your order! 🙏 We are here for anything about it.' },
                email: {
                    subject: 'Thank you {{first_name}}, we are glad you are here',
                    body:
                        'Hi {{first_name}},\n\nThank you for choosing us. If you need anything about your order, ' +
                        'just write to us.\n\nBest wishes!',
                },
            },
        },
    },
    {
        brief: "İstanbul'da yaşayan 30 yaş üstü kullanıcılara yeni sezon indirimini duyur.",
        segment: needsChanges({
            unsupported: [
                {
                    request: '30 yaş üstü',
                    reason: 'Alıcıların yaş bilgisi tutulmuyor; kitle yalnızca şehir ve son N gündeki sepete ekleme ya da alışverişle seçilebilir.',
                },
            ],
        }),
    },
    {
        brief: 'Sadık müşterilere bir şeyler gönder.',
        segment: needsChanges({
            unclear: [
                {
                    part: 'audience',
                    request: 'Sadık müşteriler',
                    missing: 'Sadakatin ölçüsü: örneğin son kaç günde alışveriş yapanlar ya da hangi şehirdekiler.',
                },
                {
                    part: 'offer',
                    request: 'bir şeyler gönder',
                    missing: 'Mesajın ne duyurduğu: bir indirim, ücretsiz kargo ya da bir teşekkür gibi.',
                },
            ],
        }),
    },
];

const normalize = (text) => text.normalize('NFC').toLocaleLowerCase('tr').replace(/\s+/gu, ' ').trim();

export function parseBrief(text) {
    const markers = MARKERS.filter((marker) => text.includes(marker));
    let brief = text;
    for (const marker of markers) brief = brief.replaceAll(marker, ' ');
    return { brief: normalize(brief), original: brief.replace(/\s+/gu, ' ').trim(), markers };
}

const findExample = (brief) => EXAMPLES.find((example) => normalize(example.brief) === brief);

export function segmentAnswer(text) {
    const { brief, original, markers } = parseBrief(text);
    const example = findExample(brief);

    if (!example) {
        return needsChanges({
            unsupported: [
                {
                    request: original,
                    reason: "Bu sahte model (mock) yalnızca README'deki örnek brief'leri tanır; bu brief onlardan biri değil.",
                },
            ],
        });
    }

    if (markers.includes('#invalid-rule') && example.segment.status === 'ok') {
        return usable([...example.segment.rule.conditions, { type: 'age', greater_than: 30 }]);
    }

    return example.segment;
}

const EMPTY = { sms: { text: '' }, email: { subject: '', body: '' }, en: { sms: { text: '' }, email: { subject: '', body: '' } } };

// Returns the draft answer and how its stream should end: 'complete', 'max_tokens' or 'drop'. With `ab`, the answer
// has variants A and B.
export function draftAnswer(text, { ab = false } = {}) {
    const { brief, markers } = parseBrief(text);
    const example = findExample(brief);
    const draft = structuredClone(example?.draft ?? EMPTY);

    if (markers.includes('#invalid-draft')) delete draft.email.body;
    if (markers.includes('#unknown-variable')) draft.sms.text += ' Kodun: {{discount_code}}';
    if (markers.includes('#too-long')) {
        draft.sms.text =
            'Merhaba {{first_name}} {{last_name}}! Sepetine eklediğin ürünler hâlâ seni bekliyor 🛒 Bugüne özel ' +
            'indirimle siparişini şimdi tamamla; fırsat gece yarısı bitiyor, kaçırma!!';
    }

    const ending = markers.includes('#drop') ? 'drop' : markers.includes('#max-tokens') ? 'max_tokens' : 'complete';

    const answer = ab
        ? { a: draft, b: structuredClone(example?.variantB ?? EMPTY) }
        : draft;

    return { text: JSON.stringify(answer, null, 2), ending };
}
