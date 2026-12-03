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
    <main class="min-h-screen bg-stone-50 px-4 py-8 text-stone-900">
        <div class="mx-auto max-w-3xl space-y-6">
            <header class="space-y-1">
                <h1 class="text-2xl font-semibold">Kampanya oluştur</h1>
                <p class="text-sm text-stone-600">
                    Brief'i yazın; önce kitle belirlenir ve doğrulanır, sonra SMS ve e-posta taslakları yazılır.
                </p>
            </header>

            <form class="space-y-3" @submit.prevent="submit">
                <label for="brief" class="block text-sm font-medium">Brief</label>
                <textarea
                    id="brief"
                    v-model="brief"
                    data-testid="brief"
                    rows="4"
                    :maxlength="BRIEF_MAX"
                    class="w-full rounded-md border border-stone-300 bg-white p-3 text-sm focus:border-stone-500 focus:outline-none"
                    placeholder="Ör. Son 30 günde sepetine ürün ekleyip alışveriş yapmayan İstanbul'daki kullanıcılara %30 indirim hatırlatması gönder."
                />
                <div class="flex flex-wrap items-center gap-3">
                    <button
                        type="submit"
                        data-testid="generate"
                        :disabled="brief.trim() === ''"
                        class="rounded-md bg-stone-900 px-4 py-2 text-sm font-medium text-white disabled:opacity-40"
                    >
                        {{ phase === 'idle' ? 'Üret' : 'Yeniden üret' }}
                    </button>
                    <button
                        v-if="busy"
                        type="button"
                        data-testid="cancel"
                        class="rounded-md border border-stone-300 px-4 py-2 text-sm"
                        @click="cancel"
                    >
                        İptal
                    </button>
                    <span
                        data-testid="generation-status"
                        :data-status="phase"
                        class="text-sm"
                        :class="{
                            'text-stone-500': busy,
                            'text-green-700': phase === 'completed',
                            'text-red-700': phase === 'failed',
                        }"
                    >
                        {{ statusText }}
                    </span>
                </div>
                <p
                    class="flex items-center gap-2 text-xs text-stone-500"
                    data-testid="claude-mode"
                    :data-mode="mode.mode"
                >
                    <span
                        class="rounded px-1.5 py-0.5 font-medium"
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
                class="space-y-2 rounded-md border border-red-200 bg-red-50 p-4 text-sm text-red-900"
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
            </section>

            <section
                v-if="audience"
                data-testid="audience"
                class="space-y-3 rounded-md border border-stone-200 bg-white p-4"
            >
                <h2 class="font-medium">Kitle</h2>
                <ul class="list-disc space-y-0.5 pl-5 text-sm">
                    <li v-for="line in audience.summary" :key="line">{{ line }}</li>
                </ul>
                <dl class="grid grid-cols-2 gap-3 sm:grid-cols-4">
                    <div v-for="item in counts" :key="item.label" class="rounded bg-stone-100 p-2">
                        <dt class="text-xs text-stone-500">{{ item.label }}</dt>
                        <dd class="text-lg font-semibold" :data-testid="`count-${item.label}`">{{ item.value }}</dd>
                    </div>
                </dl>
                <p class="text-xs text-stone-500">
                    Zaman pencereleri demo referans tarihine göre: {{ audience.counts.reference_date }}. Ulaşılabilir:
                    izni ve adresi olan kişi.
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
                    class="rounded-md border border-amber-300 bg-amber-50 p-2 text-sm text-amber-900"
                >
                    Bu taslak tamamlanmadı ya da geçersiz; kullanılamaz. Yeniden üretin.
                </p>

                <article class="space-y-2 rounded-md border border-stone-200 bg-white p-4">
                    <h2 class="font-medium">SMS</h2>
                    <p data-testid="sms-text" class="text-sm whitespace-pre-wrap">{{ texts['sms.text'] }}</p>
                    <p class="text-xs text-stone-500">
                        Şablon: <span data-testid="sms-length">{{ textLength(texts['sms.text']) }}</span> karakter
                        <template v-if="result"> · {{ rendered(result.checks.lengths.sms) }}</template>
                        <template v-else> · sınır {{ SMS_LIMIT }}</template>
                    </p>
                </article>

                <article class="space-y-2 rounded-md border border-stone-200 bg-white p-4">
                    <h2 class="font-medium">E-posta</h2>
                    <p class="text-sm">
                        <span class="mr-1 text-stone-500">Konu:</span>
                        <span data-testid="email-subject">{{ texts['email.subject'] }}</span>
                    </p>
                    <p class="text-xs text-stone-500">
                        Şablon: {{ textLength(texts['email.subject']) }} karakter
                        <template v-if="result"> · {{ rendered(result.checks.lengths.email_subject) }}</template>
                        <template v-else> · sınır {{ SUBJECT_LIMIT }}</template>
                    </p>
                    <p data-testid="email-body" class="text-sm whitespace-pre-wrap">{{ texts['email.body'] }}</p>
                </article>

                <ul
                    v-if="missingValues.length"
                    data-testid="missing-values"
                    class="list-disc space-y-1 rounded-md border border-amber-300 bg-amber-50 p-3 pl-8 text-sm text-amber-900"
                >
                    <li v-for="item in missingValues" :key="`${item.channel}-${item.field}`">
                        {{ item.channel === 'sms' ? 'SMS' : 'E-posta' }}: {{ item.recipients }} alıcıda
                        <code>{{ variable(item.field) }}</code> boş; mesajda boş kalacak.
                    </li>
                </ul>
            </section>
        </div>
    </main>
</template>
