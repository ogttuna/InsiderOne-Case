<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { useRouter } from 'vue-router';
import AppIcon from '@/components/AppIcon.vue';
import EmailPreview from '@/components/EmailPreview.vue';
import SmsPreview from '@/components/SmsPreview.vue';
import { useCampaignGeneration, type DraftField } from '@/composables/useCampaignGeneration';
import type { LengthCheck } from '@/types/campaign';
import { textLength } from '@/lib/textLength';
import { claudeMode, claudeModeText } from '@/lib/claudeMode';

const BRIEF_MAX = 2000;
const SMS_LIMIT = 160;
const SUBJECT_LIMIT = 80;

const brief = ref('');
/** Two variants, A and B, instead of one content (DECISIONS.md §25). */
const withVariants = ref(false);
const mode = claudeMode(document.querySelector<HTMLMetaElement>('meta[name="claude-mode"]'));
const modeText = claudeModeText(mode);
const { phase, error, audience, texts, textsB, abTest, result, failure, generate, cancel } = useCampaignGeneration();
const router = useRouter();

// A finished draft is saved by the server as a new campaign; continue on its own page, which survives a reload.
watch(result, (done) => {
    if (done !== null) {
        void router.push({ name: 'campaign', params: { id: done.campaign.id } });
    }
});

const busy = computed(() => phase.value === 'segment' || phase.value === 'content');
const hasDraftText = computed(() => [...Object.values(texts), ...Object.values(textsB)].some((text) => text !== ''));
const draftUnusable = computed(() => hasDraftText.value && result.value === null && !busy.value);

const statusText = computed(
    () =>
        ({
            idle: '',
            segment: 'Kitle belirleniyor…',
            content: 'İçerik yazılıyor…',
            completed: 'Tamamlandı',
            failed: 'Hata',
            cancelled: 'İptal edildi',
        })[phase.value],
);

const counts = computed(() => {
    const value = audience.value?.counts;
    return value === undefined
        ? []
        : [
              { label: 'Eşleşen', value: value.matching },
              { label: 'Ulaşılabilir', value: value.reachable },
              { label: 'SMS', value: value.sms },
              { label: 'E-posta', value: value.email },
          ];
});

const missingValues = computed(() => result.value?.checks.missing_values ?? []);

/** The drafts on screen: one content, or variants A and B side by side. */
const drafts = computed(() => {
    const a = {
        key: 'a' as const,
        texts,
        checks: result.value?.checks ?? null,
        ids: { sms: 'sms-text', subject: 'email-subject', body: 'email-body' },
    };
    if (!abTest.value) {
        return [a];
    }
    return [
        a,
        {
            key: 'b' as const,
            texts: textsB,
            checks: result.value?.checks_b ?? null,
            ids: { sms: 'sms-text-b', subject: 'email-subject-b', body: 'email-body-b' },
        },
    ];
});

// The briefs the fake Claude service knows (README); with real Claude any brief works.
const EXAMPLES = [
    {
        label: 'İstanbul, %30 indirim',
        brief: "Son 30 günde sepetine ürün ekleyip alışveriş yapmayan İstanbul'daki kullanıcılara %30 indirim hatırlatması gönder. Samimi ama kısa olsun.",
    },
    {
        label: 'Ankara, ücretsiz kargo',
        brief: "Son 14 günde sepetine ürün ekleyip alışveriş yapmayan Ankara'daki kullanıcılara ücretsiz kargo hatırlatması gönder.",
    },
    { label: 'Teşekkür mesajı', brief: 'Son 7 günde alışveriş yapan kullanıcılara teşekkür mesajı gönder.' },
];

type StepState = 'pending' | 'active' | 'done' | 'failed';

/** Where the generation is: audience, then drafts, then the saved campaign. */
const steps = computed<{ label: string; state: StepState }[]>(() => {
    const p = phase.value;
    const audienceDone = audience.value !== null;
    const failedNow = p === 'failed' || p === 'cancelled';
    return [
        {
            label: 'Kitle',
            state: audienceDone ? 'done' : p === 'segment' ? 'active' : failedNow ? 'failed' : 'pending',
        },
        {
            label: abTest.value ? 'İki varyant' : 'İçerik',
            state:
                result.value !== null
                    ? 'done'
                    : p === 'content'
                      ? 'active'
                      : failedNow && audienceDone
                        ? 'failed'
                        : 'pending',
        },
        { label: 'Kaydedildi', state: result.value !== null ? 'done' : 'pending' },
    ];
});

function useExample(text: string): void {
    if (!busy.value) {
        brief.value = text;
    }
}

function submit(): void {
    if (brief.value.trim() !== '') {
        void generate(brief.value, withVariants.value);
    }
}

function variable(name: string): string {
    return `{{${name}}}`;
}

function length(
    value: Record<DraftField, string>,
    field: DraftField,
    check: LengthCheck | undefined,
    limit: number,
): string {
    const template = `Şablon ${textLength(value[field])} karakter`;
    if (check === undefined) {
        return `${template} · sınır ${limit}`;
    }
    return check.recipients === 0
        ? `${template} · bu kanaldan ulaşılabilir alıcı yok`
        : `${template} · değerler yerleşince en uzun ${check.longest} / ${check.limit}`;
}
</script>

<template>
    <div class="min-w-0 space-y-6">
        <header class="space-y-1.5">
            <h1 class="page-title">Kampanya oluştur</h1>
            <p class="page-lead">
                Brief'i yazın: önce kitle belirlenir ve doğrulanır, sonra SMS ve e-posta taslakları yazılır. Taslak
                kaydedilir; siz inceleyip onaylayana kadar hiçbir şey gönderilmez.
            </p>
        </header>

        <form class="card space-y-5" @submit.prevent="submit">
            <div class="space-y-2">
                <div class="flex items-baseline justify-between gap-2">
                    <label for="brief" class="label">Brief</label>
                    <span class="hint tabular-nums">{{ brief.length }} / {{ BRIEF_MAX }}</span>
                </div>
                <textarea
                    id="brief"
                    v-model="brief"
                    data-testid="brief"
                    rows="4"
                    :maxlength="BRIEF_MAX"
                    class="field text-[15px] leading-relaxed"
                    placeholder="Ör. Son 30 günde sepetine ürün ekleyip alışveriş yapmayan İstanbul'daki kullanıcılara %30 indirim hatırlatması gönder."
                    aria-describedby="brief-examples"
                    @keydown.ctrl.enter.prevent="submit"
                    @keydown.meta.enter.prevent="submit"
                />
                <div id="brief-examples" class="flex flex-wrap items-center gap-1.5">
                    <span class="hint mr-0.5">Örnek brief:</span>
                    <button
                        v-for="example in EXAMPLES"
                        :key="example.label"
                        type="button"
                        class="rounded-full border border-line bg-paper px-2.5 py-1 text-xs text-ink-soft transition-colors hover:border-accent/40 hover:bg-accent-soft hover:text-accent-strong disabled:opacity-40"
                        :disabled="busy"
                        @click="useExample(example.brief)"
                    >
                        {{ example.label }}
                    </button>
                </div>
            </div>

            <label
                class="flex cursor-pointer items-start gap-3 rounded-xl border p-3.5 transition-colors"
                :class="
                    withVariants ? 'border-variant-a/40 bg-variant-a-soft/50' : 'border-line hover:border-line-strong'
                "
            >
                <input
                    v-model="withVariants"
                    type="checkbox"
                    data-testid="ab-test"
                    class="mt-0.5 size-4 accent-variant-a"
                    :disabled="busy"
                />
                <span class="space-y-0.5">
                    <span class="flex items-center gap-2 text-sm font-medium">
                        <AppIcon name="split" class="text-variant-a" />
                        A/B testi: iki içerik varyantı üret
                    </span>
                    <span class="block text-xs leading-relaxed text-ink-soft">
                        Claude aynı teklifle birbirinden farklı iki varyant yazar. Onayda kitle kişi bazında yaklaşık
                        yarıya bölünür; herkes iki kanalda da aynı varyantı alır.
                    </span>
                </span>
            </label>

            <div class="flex flex-wrap items-center gap-3">
                <button type="submit" data-testid="generate" :disabled="brief.trim() === ''" class="btn btn-primary">
                    <AppIcon name="sparkle" />
                    {{ phase === 'idle' ? 'Üret' : 'Yeniden üret' }}
                </button>
                <button v-if="busy" type="button" data-testid="cancel" class="btn btn-secondary" @click="cancel">
                    İptal
                </button>
                <span
                    data-testid="generation-status"
                    :data-status="phase"
                    class="text-sm"
                    role="status"
                    :class="{
                        'text-ink-muted': busy,
                        'text-accent-strong': phase === 'completed',
                        'text-red-700': phase === 'failed',
                    }"
                    >{{ statusText }}</span
                >
                <span class="hint ml-auto hidden sm:inline">Ctrl + Enter ile de üretebilirsiniz.</span>
            </div>

            <ol v-if="phase !== 'idle'" class="flex flex-wrap items-center gap-2 text-xs" aria-label="Üretim adımları">
                <li v-for="(step, index) in steps" :key="step.label" class="flex items-center gap-2">
                    <span
                        class="badge py-1"
                        :class="{
                            'bg-paper text-ink-muted': step.state === 'pending',
                            'bg-accent-soft text-accent-strong': step.state === 'active',
                            'bg-ink text-white': step.state === 'done',
                            'bg-red-100 text-red-900': step.state === 'failed',
                        }"
                    >
                        <span
                            v-if="step.state === 'active'"
                            class="size-2 animate-pulse rounded-full bg-accent motion-reduce:animate-none"
                            aria-hidden="true"
                        ></span>
                        <AppIcon v-else-if="step.state === 'done'" name="check" class="size-3.5" />
                        {{ index + 1 }}. {{ step.label }}
                    </span>
                    <span v-if="index < steps.length - 1" class="h-px w-4 bg-line-strong" aria-hidden="true"></span>
                </li>
            </ol>

            <p
                class="flex items-center gap-2 border-t border-line pt-4 text-xs text-ink-muted"
                data-testid="claude-mode"
                :data-mode="mode.mode"
            >
                <span
                    class="badge rounded-md"
                    :class="mode.mode === 'real' ? 'bg-accent-soft text-accent-strong' : 'bg-amber-100 text-amber-900'"
                >
                    {{ modeText.label }}
                </span>
                {{ modeText.detail }}
            </p>
        </form>

        <section
            v-if="phase === 'failed'"
            data-testid="generation-error"
            :data-code="failure?.code ?? 'request'"
            class="notice space-y-2 border-red-200 bg-red-50 text-red-900"
            role="alert"
        >
            <p class="flex items-center gap-2 font-medium"><AppIcon name="alert" /> {{ error }}</p>
            <ul v-if="failure?.unsupported.length" class="list-disc space-y-1 pl-5" data-testid="unsupported">
                <li v-for="item in failure.unsupported" :key="item.request">
                    <span class="font-medium">Desteklenmiyor</span> (“{{ item.request }}”): {{ item.reason }}
                </li>
            </ul>
            <ul v-if="failure?.unclear.length" class="list-disc space-y-1 pl-5" data-testid="unclear">
                <li v-for="item in failure.unclear" :key="item.part + item.request">
                    <span class="font-medium">{{ item.part === 'audience' ? 'Kitle' : 'Teklif' }} belirsiz</span>
                    (“{{ item.request }}”): {{ item.missing }}
                </li>
            </ul>
            <ul v-if="failure?.problems.length" class="list-disc space-y-1 pl-5">
                <li v-for="problem in failure.problems" :key="problem">{{ problem }}</li>
            </ul>
            <p v-if="failure?.unsupported.length || failure?.unclear.length" class="text-xs">
                Brief'i düzenleyip yeniden üretin.
            </p>
        </section>

        <section v-if="audience" data-testid="audience" class="card space-y-4">
            <div class="flex items-center gap-2">
                <AppIcon name="users" class="text-ink-muted" />
                <h2 class="card-title">Kitle</h2>
            </div>
            <ul class="flex flex-wrap gap-1.5 text-sm">
                <li v-for="line in audience.summary" :key="line" class="rounded-lg bg-paper px-2.5 py-1 text-ink">
                    {{ line }}
                </li>
            </ul>
            <dl class="grid grid-cols-2 gap-2 sm:grid-cols-4">
                <div v-for="item in counts" :key="item.label" class="stat">
                    <dt>{{ item.label }}</dt>
                    <dd :data-testid="`count-${item.label}`">{{ item.value }}</dd>
                </div>
            </dl>
            <p class="hint">
                Zaman pencereleri demo referans tarihine göre: {{ audience.counts.reference_date }}. Ulaşılabilir: izni
                ve adresi olan kişi.
            </p>
        </section>

        <section
            v-if="audience || hasDraftText"
            data-testid="draft"
            class="space-y-4"
            :class="{ 'opacity-60': draftUnusable }"
        >
            <p
                v-if="draftUnusable"
                data-testid="draft-unusable"
                class="notice border-amber-300 bg-amber-50 text-amber-900"
            >
                Bu taslak tamamlanmadı ya da geçersiz; kullanılamaz. Yeniden üretin.
            </p>

            <div class="grid gap-4" :class="{ 'lg:grid-cols-2': drafts.length === 2 }">
                <div v-for="draft in drafts" :key="draft.key" class="space-y-3" :data-testid="`draft-${draft.key}`">
                    <h2 v-if="abTest" class="flex items-center gap-2 text-sm font-semibold">
                        <span class="variant-dot" :class="draft.key === 'a' ? 'bg-variant-a' : 'bg-variant-b'">{{
                            draft.key.toUpperCase()
                        }}</span>
                        Varyant {{ draft.key.toUpperCase() }}
                    </h2>
                    <div class="grid gap-3" :class="{ 'md:grid-cols-2': drafts.length === 1 }">
                        <SmsPreview
                            :text="draft.texts['sms.text']"
                            :text-testid="draft.ids.sms"
                            :note="length(draft.texts, 'sms.text', draft.checks?.lengths.sms, SMS_LIMIT)"
                        />
                        <EmailPreview
                            :subject="draft.texts['email.subject']"
                            :body="draft.texts['email.body']"
                            :subject-testid="draft.ids.subject"
                            :body-testid="draft.ids.body"
                            :subject-note="
                                length(draft.texts, 'email.subject', draft.checks?.lengths.email_subject, SUBJECT_LIMIT)
                            "
                        />
                    </div>
                </div>
            </div>

            <ul
                v-if="missingValues.length"
                data-testid="missing-values"
                class="notice list-disc space-y-1 border-amber-300 bg-amber-50 pl-8 text-amber-900"
            >
                <li v-for="item in missingValues" :key="`${item.channel}-${item.field}`">
                    {{ item.channel === 'sms' ? 'SMS' : 'E-posta' }}: {{ item.recipients }} alıcıda
                    <code>{{ variable(item.field) }}</code> boş; mesajda boş kalacak.
                </li>
            </ul>
        </section>
    </div>
</template>
