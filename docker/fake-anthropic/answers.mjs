// What the fake Claude service answers (DECISIONS.md §15). It recognises a few example briefs by exact text (case
// and spacing ignored) and says plainly that it does not support anything else. There is deliberately no language
// understanding: an example with one extra word is no longer recognised, so no condition can be silently dropped.
//
// Markers appended to a recognised brief make the next answer go wrong on purpose, for manual checks:
//   #invalid-rule       the audience rule has an unsupported condition (the backend rejects it, no content call)
//   #invalid-draft      the draft JSON misses email.body
//   #unknown-variable   the SMS uses {{discount_code}}
//   #too-long           the SMS exceeds 160 characters once names are filled in
//   #max-tokens         the draft stream ends with stop_reason "max_tokens"
//   #drop               the draft stream's connection is closed halfway

export const MARKERS = ['#invalid-rule', '#invalid-draft', '#unknown-variable', '#too-long', '#max-tokens', '#drop'];

const cartAbandoners = (city, days) => ({
    status: 'ok',
    rule: {
        conditions: [
            { type: 'city', equals: city },
            { type: 'activity', event: 'cart_add', happened: true, within_days: days },
            { type: 'activity', event: 'purchase', happened: false, within_days: days },
        ],
    },
});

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
        },
    },
    {
        brief: 'Son 7 günde alışveriş yapan kullanıcılara teşekkür mesajı gönder.',
        segment: {
            status: 'ok',
            rule: { conditions: [{ type: 'activity', event: 'purchase', happened: true, within_days: 7 }] },
        },
        draft: {
            sms: { text: 'Teşekkürler {{first_name}}! 💙 Bizi tercih ettiğin için mutluyuz. Siparişin yolda.' },
            email: {
                subject: 'Alışverişin için teşekkürler, {{first_name}} 💙',
                body:
                    'Merhaba {{first_name}},\n\nSon alışverişin için teşekkür ederiz. Siparişinle ilgili bir ' +
                    'sorunda bize her zaman yazabilirsin.\n\nSevgiler!',
            },
        },
    },
    {
        brief: "İstanbul'da yaşayan 30 yaş üstü kullanıcılara yeni sezon indirimini duyur.",
        segment: {
            status: 'unsupported',
            unsupported: [
                {
                    request: '30 yaş üstü',
                    reason: 'Alıcıların yaş bilgisi tutulmuyor; kitle yalnızca şehir ve son N gündeki sepete ekleme ya da alışverişle seçilebilir.',
                },
            ],
        },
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
        return {
            status: 'unsupported',
            unsupported: [
                {
                    request: original,
                    reason: "Bu sahte model (mock) yalnızca README'deki örnek brief'leri tanır; bu brief onlardan biri değil.",
                },
            ],
        };
    }

    if (markers.includes('#invalid-rule') && example.segment.status === 'ok') {
        return {
            status: 'ok',
            rule: { conditions: [...example.segment.rule.conditions, { type: 'age', greater_than: 30 }] },
        };
    }

    return example.segment;
}

// Returns the draft answer and how its stream should end: 'complete', 'max_tokens' or 'drop'.
export function draftAnswer(text) {
    const { brief, markers } = parseBrief(text);
    const example = findExample(brief);
    const draft = structuredClone(example?.draft ?? { sms: { text: '' }, email: { subject: '', body: '' } });

    if (markers.includes('#invalid-draft')) delete draft.email.body;
    if (markers.includes('#unknown-variable')) draft.sms.text += ' Kodun: {{discount_code}}';
    if (markers.includes('#too-long')) {
        draft.sms.text =
            'Merhaba {{first_name}} {{last_name}}! Sepetine eklediğin ürünler hâlâ seni bekliyor 🛒 Bugüne özel ' +
            'indirimle siparişini şimdi tamamla; fırsat gece yarısı bitiyor, kaçırma!!';
    }

    const ending = markers.includes('#drop') ? 'drop' : markers.includes('#max-tokens') ? 'max_tokens' : 'complete';

    return { text: JSON.stringify(draft, null, 2), ending };
}
