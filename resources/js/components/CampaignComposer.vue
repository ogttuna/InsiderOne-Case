<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { useRouter } from 'vue-router';
import { useCampaignGeneration } from '@/composables/useCampaignGeneration';
import type { LengthCheck } from '@/types/campaign';
import { textLength } from '@/lib/textLength';
import { claudeMode, claudeModeText } from '@/lib/claudeMode';

const BRIEF_MAX = 2000;
const SMS_LIMIT = 160;
const SUBJECT_LIMIT = 80;

const brief = ref('');
const mode = claudeMode(document.querySelector<HTMLMetaElement>('meta[name="claude-mode"]'));
const modeText = claudeModeText(mode);
const { phase, error, audience, texts, result, failure, generate, cancel } = useCampaignGeneration();
const router = useRouter();

// A finished draft is saved by the server as a new campaign; continue on its own page, which survives a reload.
watch(result, (done) => {
    if (done !== null) {
        void router.push({ name: 'campaign', params: { id: done.campaign.id } });
    }
});

const busy = computed(() => phase.value === 'segment' || phase.value === 'content');
const hasDraftText = computed(() => Object.values(texts).some((text) => text !== ''));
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
            label: 'İçerik',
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
        void generate(brief.value);
    }
}

function variable(name: string): string {
    return `{{${name}}}`;
}

function rendered(check: LengthCheck | undefined): string {
    if (check === undefined) {
        return '';
    }
    return check.recipients === 0
        ? `Bu kanaldan ulaşılabilir alıcı yok · ${check.longest} / ${check.limit}`
        : `Değerler yerleşince en uzun: ${check.longest} / ${check.limit} · ${check.recipients} alıcı`;
}
</script>

<template>
    <div class="min-w-0 space-y-6">
        <header class="space-y-1">
            <h1 class="text-2xl font-semibold tracking-tight">Kampanya oluştur</h1>
            <p class="text-sm text-stone-600">
                Brief'i yazın; önce kitle belirlenir ve doğrulanır, sonra SMS ve e-posta taslakları yazılır. Taslak
                kaydedilir, siz inceleyip onaylayana kadar hiçbir şey gönderilmez.
            </p>
        </header>

        <form class="card space-y-4" @submit.prevent="submit">
            <div class="space-y-1.5">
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
                    class="field"
                    placeholder="Ör. Son 30 günde sepetine ürün ekleyip alışveriş yapmayan İstanbul'daki kullanıcılara %30 indirim hatırlatması gönder."
                    aria-describedby="brief-examples"
                    @keydown.ctrl.enter.prevent="submit"
                    @keydown.meta.enter.prevent="submit"
                />
                <div id="brief-examples" class="flex flex-wrap items-center gap-1.5">
                    <span class="hint">Örnekler:</span>
                    <button
                        v-for="example in EXAMPLES"
                        :key="example.label"
                        type="button"
                        class="rounded-full border border-stone-200 bg-stone-50 px-2.5 py-0.5 text-xs text-stone-700 hover:border-stone-300 hover:bg-stone-100 disabled:opacity-40"
                        :disabled="busy"
                        @click="useExample(example.brief)"
                    >
                        {{ example.label }}
                    </button>
                </div>
            </div>

            <div class="flex flex-wrap items-center gap-3">
                <button type="submit" data-testid="generate" :disabled="brief.trim() === ''" class="btn btn-primary">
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
                        'text-stone-500': busy,
                        'text-emerald-700': phase === 'completed',
                        'text-red-700': phase === 'failed',
                    }"
                    >{{ statusText }}</span
                >
                <span class="hint ml-auto hidden sm:inline">Ctrl + Enter ile de üretebilirsiniz.</span>
            </div>

            <ol v-if="phase !== 'idle'" class="flex flex-wrap items-center gap-2 text-xs" aria-label="Üretim adımları">
                <li v-for="(step, index) in steps" :key="step.label" class="flex items-center gap-2">
                    <span
                        class="badge"
                        :class="{
                            'bg-stone-100 text-stone-500': step.state === 'pending',
                            'bg-sky-100 text-sky-900': step.state === 'active',
                            'bg-emerald-100 text-emerald-900': step.state === 'done',
                            'bg-red-100 text-red-900': step.state === 'failed',
                        }"
                    >
                        <span
                            v-if="step.state === 'active'"
                            class="size-2 animate-pulse rounded-full bg-sky-500"
                            aria-hidden="true"
                        ></span>
                        {{ index + 1 }}. {{ step.label }}
                    </span>
                    <span v-if="index < steps.length - 1" class="text-stone-300" aria-hidden="true">→</span>
                </li>
            </ol>

            <p class="flex items-center gap-2 text-xs text-stone-500" data-testid="claude-mode" :data-mode="mode.mode">
                <span
                    class="badge rounded-md"
                    :class="mode.mode === 'real' ? 'bg-sky-100 text-sky-900' : 'bg-amber-100 text-amber-900'"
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
            <p class="font-medium">{{ error }}</p>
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

        <section v-if="audience" data-testid="audience" class="card space-y-3">
            <h2 class="card-title">Kitle</h2>
            <ul class="list-disc space-y-0.5 pl-5 text-sm">
                <li v-for="line in audience.summary" :key="line">{{ line }}</li>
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

            <div class="grid gap-4 md:grid-cols-2">
                <article class="card space-y-2">
                    <h2 class="card-title">SMS</h2>
                    <p data-testid="sms-text" class="min-h-10 text-sm whitespace-pre-wrap">{{ texts['sms.text'] }}</p>
                    <p class="hint">
                        Şablon: <span data-testid="sms-length">{{ textLength(texts['sms.text']) }}</span> karakter
                        <template v-if="result"> · {{ rendered(result.checks.lengths.sms) }}</template>
                        <template v-else> · sınır {{ SMS_LIMIT }}</template>
                    </p>
                </article>

                <article class="card space-y-2">
                    <h2 class="card-title">E-posta</h2>
                    <p class="text-sm">
                        <span class="mr-1 text-stone-500">Konu:</span>
                        <span data-testid="email-subject" class="font-medium">{{ texts['email.subject'] }}</span>
                    </p>
                    <p class="hint">
                        Şablon: {{ textLength(texts['email.subject']) }} karakter
                        <template v-if="result"> · {{ rendered(result.checks.lengths.email_subject) }}</template>
                        <template v-else> · sınır {{ SUBJECT_LIMIT }}</template>
                    </p>
                    <p data-testid="email-body" class="text-sm whitespace-pre-wrap">{{ texts['email.body'] }}</p>
                </article>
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
