// A bounded, deterministic demo grammar, not an LLM. Every unconsumed word rejects the brief:
// recognising a city must never silently discard another audience condition or offer detail.
const fold = (text) => text.normalize('NFD').replace(/\p{M}/gu, '').toLowerCase().replaceAll('ı', 'i');
const escape = (text) => text.replace(/[.*+?^${}()|[\]\\]/gu, '\\$&');
const issue = (request, reason) => ({ request, reason });

export const DEMO_CITIES = ['İstanbul', 'Ankara', 'İzmir', 'Bursa', 'Antalya'];

export function interpretBrief(original, { cities = DEMO_CITIES } = {}) {
    const normalized = original.normalize('NFC').replace(/[’‘ʼ]/gu, "'").replace(/\s+/gu, ' ').trim();
    let rest = fold(normalized);
    const unsupported = [];
    const unclear = [];
    const conditions = [];
    const consume = (pattern) => {
        const matches = [...rest.matchAll(pattern)];
        rest = rest.replace(pattern, ' ');
        return matches;
    };
    const missing = (part, request, detail) => unclear.push({ part, request, missing: detail });

    if (/\b(?:veya|ya da|sonra|once|ardindan)\b/u.test(rest) || /ekledikten|yaptiktan/u.test(rest)) {
        unsupported.push(
            issue(
                normalized,
                'Mock yalnızca birlikte sağlanan koşulları destekler; alternatif kitle ve olay sırası desteklenmiyor.',
            ),
        );
    }
    if (/\b(?:vip|sadik)\b/u.test(rest)) {
        missing(
            'audience',
            normalized,
            'VIP ya da sadakat için şehir ve son N gündeki etkinliklerle açık bir ölçüt yazın.',
        );
    }

    // Preserve the spelling of a literal coupon; never create one. Other spellings remain unconsumed.
    const codeMatches = [...normalized.matchAll(/\b([A-Z0-9][A-Z0-9_-]{1,31})\s+(?:kupon\s+)?kodu(?:yla|nu)?\b/gu)];
    const codes = [...new Set(codeMatches.map((match) => match[1]))];
    for (const match of codeMatches) rest = rest.replaceAll(fold(match[0]), ' ');
    if (codes.length > 1) unsupported.push(issue(normalized, 'Mock tek bir promosyon kodu destekler.'));

    const percentages = consume(/%\s*(\d+(?:[.,]\d+)?)/gu).map((match) => Number(match[1].replace(',', '.')));
    if (new Set(percentages).size > 1 || percentages.some((n) => !Number.isInteger(n) || n < 1 || n > 100)) {
        unsupported.push(issue(normalized, 'Mock tek bir tam sayı indirim oranı destekler: %1–%100.'));
    }
    const noDiscount = consume(/\bindirimsiz\b/gu).length > 0;
    const discount = consume(/\bindirim(?:i|ini|le|li)?\b/gu).length > 0;
    const shipping = consume(/\bucretsiz kargo\b/gu).length > 0;
    const thanks = consume(/\btesekkur\b/gu).length > 0;
    const reminder = consume(/\b(?:sepet\s+)?hatirlat(?:ma(?:si|sini)?)?\b/gu).length > 0;
    if (noDiscount && (percentages.length || discount))
        unsupported.push(issue(normalized, 'İndirim isteği kendi içinde çelişiyor.'));
    if (percentages.length && !discount)
        unsupported.push(issue(normalized, 'Yüzde oranının indirim olduğunu açıkça yazın.'));
    if (discount && percentages.length === 0) missing('offer', 'indirim', 'İndirim oranını belirtin.');
    if (!discount && !shipping && !thanks && !reminder && codes.length === 0) {
        missing(
            'offer',
            normalized,
            'İndirim, ücretsiz kargo, sepet hatırlatması veya teşekkür gibi açık bir mesaj amacı yazın.',
        );
    }

    const selectedCities = [];
    for (const name of cities) {
        const pattern = new RegExp(`\\b${escape(fold(name))}(?:'?(?:daki|deki|taki|teki|da|de|ta|te))?\\b`, 'gu');
        if (consume(pattern).length) selectedCities.push(name);
    }
    if (selectedCities.length > 1) unsupported.push(issue(normalized, 'Mock tek bir şehir destekler.'));
    if (selectedCities.length === 1) conditions.push({ type: 'city', equals: selectedCities[0] });

    const periods = consume(/\bson\s+(\d+)\s+gun(?:de|\s+icinde)?\b/gu).map((match) => Number(match[1]));
    if (new Set(periods).size > 1 || periods.some((n) => n < 1 || n > 365)) {
        unsupported.push(issue(normalized, 'Mock bütün etkinlikler için aynı 1–365 günlük pencereyi destekler.'));
    }
    const cart = consume(/\bsepet(?:ine|e|lerine)\s+(?:urun\s+)?ekle(?:yip|yen|mis)(?:ler(?:e)?|lere)?\b/gu).length > 0;
    const notPurchased =
        consume(/\b(?:alisveris yapma(?:yan|mis)|satin alma(?:yan|mis))(?:lar(?:a)?|ler(?:e)?)?\b/gu).length > 0;
    const purchased =
        consume(/\b(?:alisveris yap(?:an|mis)|satin al(?:an|mis))(?:lar(?:a)?|ler(?:e)?)?\b/gu).length > 0;
    if (notPurchased && purchased) unsupported.push(issue(normalized, 'Alışveriş koşulları birbiriyle çelişiyor.'));
    if (cart || notPurchased || purchased) {
        if (periods.length === 0) missing('audience', normalized, 'Etkinlikler için son kaç güne bakılacağını yazın.');
        else {
            if (cart) conditions.push({ type: 'activity', event: 'cart_add', happened: true, within_days: periods[0] });
            if (notPurchased || purchased)
                conditions.push({ type: 'activity', event: 'purchase', happened: purchased, within_days: periods[0] });
        }
    } else if (periods.length)
        unsupported.push(issue(normalized, 'Gün sayısının hangi etkinliğe ait olduğu belirtilmeli.'));
    if (conditions.length === 0 && unclear.length === 0)
        missing('audience', normalized, 'En az bir şehir veya etkinlik koşulu yazın.');

    const formal = /\bresmi\b/u.test(rest);
    // Only harmless phrasing is ignored. Unknown filters, negations, numbers, dates, URLs and #markers remain.
    consume(
        /\b(?:lutfen|yasayan|bulunan|olan|kullanicilara|kullanicilar|musterilere|musteriler|kisilere|kisiler|mesaji|mesaj|duyurusu|duyur|gonder|samimi|kisa|resmi|notr|olsun|ve|ama)\b/gu,
    );
    rest = rest.replace(/[.,!?:;'"()\s]+/gu, ' ').trim();
    if (rest)
        unsupported.push(
            issue(
                normalized,
                `Mock bu parçayı yorumlayamadı: “${rest}”. Koşul atlanmadı. Şehir, son N gün, sepet ve alışveriş koşullarıyla yeniden yazın.`,
            ),
        );

    return {
        segment:
            unsupported.length || unclear.length
                ? { status: 'needs_changes', rule: null, unsupported, unclear }
                : { status: 'ok', rule: { conditions }, unsupported: [], unclear: [] },
        offer: { percent: percentages[0] ?? null, code: codes[0] ?? null, shipping, thanks, reminder, cart, formal },
    };
}

export function writeDraft(offer, variantB = false) {
    const { percent, code, shipping, thanks, cart, formal } = offer;
    const trPurpose = thanks
        ? variantB
            ? 'Bizi tercih ettiğiniz için teşekkür ederiz.'
            : 'Alışverişiniz için teşekkürler.'
        : cart
          ? variantB
              ? 'Sepetinizi hatırlatmak istedik.'
              : 'Sepetiniz için bir hatırlatma.'
          : variantB
            ? 'Kampanya bilgilerimizi paylaşıyoruz.'
            : 'Kampanyamızdan haberiniz olsun.';
    const enPurpose = thanks
        ? variantB
            ? 'Thank you for choosing us.'
            : 'Thanks for your purchase.'
        : cart
          ? variantB
              ? 'A quick reminder about your cart.'
              : 'A reminder about your cart.'
          : variantB
            ? 'Here are our campaign details.'
            : 'News about our campaign.';
    const trOffer = [
        percent === null ? '' : `%${percent} indirim.`,
        shipping ? 'Ücretsiz kargo.' : '',
        code ? `Kod: ${code}.` : '',
    ]
        .filter(Boolean)
        .join(' ');
    const enOffer = [
        percent === null ? '' : `${percent}% off.`,
        shipping ? 'Free shipping.' : '',
        code ? `Code: ${code}.` : '',
    ]
        .filter(Boolean)
        .join(' ');
    const texts = (purpose, offer, tr) => {
        const greeting = tr ? 'Merhaba' : formal ? 'Hello' : 'Hi';
        return {
            sms: {
                text: `${variantB ? '{{first_name}},' : `${greeting} {{first_name}},`} ${purpose}${offer ? ` ${offer}` : ''}`,
            },
            email: {
                subject: `${purpose}${percent === null ? '' : tr ? ` %${percent} indirim` : ` ${percent}% off`}`,
                body: `${greeting} {{first_name}},\n\n${purpose}${offer ? `\n\n${offer}` : ''}\n\n${tr ? 'İyi günler!' : 'Have a nice day!'}`,
            },
        };
    };
    return { ...texts(trPurpose, trOffer, true), en: texts(enPurpose, enOffer, false) };
}
