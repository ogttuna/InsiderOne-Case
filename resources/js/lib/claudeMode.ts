/** Which model generation uses, as the server put it on the page (`<meta name="claude-mode">`, DECISIONS.md §20). */
export interface ClaudeMode {
    mode: string;
    model: string;
    ready: boolean;
}

type ModeMeta = Pick<HTMLMetaElement, 'content'> & { dataset: Record<string, string | undefined> };

/** Pass `document.querySelector('meta[name="claude-mode"]')`. */
export function claudeMode(meta: ModeMeta | null): ClaudeMode {
    return {
        mode: meta?.content ?? 'unknown',
        model: meta?.dataset.model ?? '',
        ready: meta?.dataset.ready === 'true',
    };
}

/** What the generation screen says about the model in use: the fake service is never mistaken for Claude. */
export function claudeModeText({ mode, model, ready }: ClaudeMode): { label: string; detail: string } {
    if (mode === 'fake') {
        return {
            label: 'Mock',
            detail: 'Sahte Claude servisi çalışıyor; şehir, gün, sepet/alışveriş koşulları ve açık teklifleri sınırlı kurallarla yorumlar. Desteklemediği ifadeleri atlamaz.',
        };
    }
    if (mode === 'real') {
        return ready
            ? { label: 'Gerçek Claude', detail: `Üretim Claude API ile yapılıyor (${model}).` }
            : {
                  label: 'Gerçek Claude',
                  detail: 'Gerçek Claude seçili ama API anahtarı tanımlı değil; üretim yapılandırma hatası verir.',
              };
    }
    return {
        label: 'Bilinmeyen mod',
        detail: `ANTHROPIC_MODE "${mode}" tanınmıyor; üretim yapılandırma hatası verir.`,
    };
}
