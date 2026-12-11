<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { RouterLink } from 'vue-router';
import AppIcon from '@/components/AppIcon.vue';
import ConfirmDialog from '@/components/ConfirmDialog.vue';
import StateMessage from '@/components/StateMessage.vue';
import { POLL_MS, useDelivery } from '@/composables/useDelivery';
import { CHANNEL_TEXT, ISSUE_TEXT, SKIP_TEXT, STATUS_TEXT, STATUS_TONE } from '@/lib/delivery';
import { nextPollDelay } from '@/lib/polling';
import { browserTimeZone, formatInZone, zoneLabel } from '@/lib/schedule';
import type { ChannelCounts, DeliveryMessage, DeliveryReason, DeliveryState, VariantCounts } from '@/types/delivery';

const props = defineProps<{ id: number }>();

const {
    delivery,
    loadError,
    pollError,
    failures,
    updatedAt,
    polling,
    cancelling,
    cancelNotice,
    refresh,
    cancelSchedule,
    dispose,
} = useDelivery(props.id);

// Times are shown on this browser's clock with the zone named (DECISIONS.md §24).
const zone = browserTimeZone();

const cancelOpen = ref(false);
async function confirmCancel(): Promise<void> {
    if (cancelling.value) return;
    cancelOpen.value = false;
    await cancelSchedule();
}

const STATE_TEXT: Record<DeliveryState, string> = {
    draft: 'Kampanya henüz onaylanmadı; gönderim onaydan sonra başlar.',
    not_sent: 'Bu kampanya gönderim adımı eklenmeden önce onaylandı. Otomatik gönderilmez.',
    scheduled: 'Gönderim planlandı',
    cancelled: 'Planlanan gönderim iptal edildi',
    sending: 'Gönderiliyor',
    done: 'Gönderim tamamlandı',
};

const STATE_TONE: Record<DeliveryState, string> = {
    draft: 'bg-paper text-ink-soft ring-1 ring-line',
    not_sent: 'bg-paper text-ink-soft ring-1 ring-line',
    scheduled: 'bg-variant-a-soft text-variant-a',
    cancelled: 'bg-paper text-ink-soft ring-1 ring-line',
    sending: 'bg-sky-100 text-sky-900',
    done: 'bg-accent-soft text-accent-strong',
};

const CHANNELS = [
    { key: 'sms', label: 'SMS', icon: 'sms' },
    { key: 'email', label: 'E-posta', icon: 'mail' },
] as const;

/** The outcome counts, in the order a marketer reads them; problems are coloured only when there are any. */
const OUTCOMES: { key: 'sent' | 'pending' | 'skipped' | 'failed' | 'unknown'; label: string; tone: string }[] = [
    { key: 'sent', label: 'Gönderildi', tone: 'text-accent-strong' },
    { key: 'pending', label: 'Bekliyor', tone: 'text-sky-800' },
    { key: 'skipped', label: 'Atlandı', tone: 'text-ink' },
    { key: 'failed', label: 'Başarısız', tone: 'text-red-700' },
    { key: 'unknown', label: 'Sonuç bilinmiyor', tone: 'text-amber-700' },
];

/** Per channel: every count of the report, each in an element tests and readers can find by `data-count`. */
const CHANNEL_DETAILS: { key: keyof ChannelCounts; label: string; title?: string }[] = [
    { key: 'total', label: 'Toplam' },
    { key: 'sent', label: 'Gönderildi' },
    { key: 'pending', label: 'Bekliyor' },
    { key: 'skipped', label: 'Atlandı' },
    { key: 'failed', label: 'Başarısız' },
    { key: 'unknown', label: 'Sonuç bilinmiyor' },
    { key: 'retried', label: 'Yeniden denenen', title: 'Birden fazla denemesi olan mesaj' },
    { key: 'calls', label: 'Provider çağrısı', title: 'Gönderim ve durum sorgusu çağrıları' },
    { key: 'rate_limited', label: '429 yanıtı', title: "Provider'ın 'yavaşla' (429) yanıtı" },
];

const VARIANT_KEYS = ['a', 'b'] as const;
const VARIANT_FILTERS = ['all', 'a', 'b'] as const;

type Filter = 'all' | 'problems' | 'sent' | 'open';

const FILTERS: { key: Filter; label: string }[] = [
    { key: 'all', label: 'Tümü' },
    { key: 'problems', label: 'Sorunlu' },
    { key: 'open', label: 'Bekleyen' },
    { key: 'sent', label: 'Gönderildi' },
];

const filter = ref<Filter>('all');
const variantFilter = ref<'all' | 'a' | 'b'>('all');
/** Messages whose full text is open; the list shows one line of each otherwise. */
const expanded = ref(new Set<number>());

function toggle(id: number): void {
    const next = new Set(expanded.value);
    if (!next.delete(id)) {
        next.add(id);
    }
    expanded.value = next;
}

const finished = computed(() => (delivery.value === null ? 0 : delivery.value.total - delivery.value.pending));
const percent = computed(() =>
    delivery.value === null || delivery.value.total === 0
        ? 0
        : Math.round((finished.value / delivery.value.total) * 100),
);
const unknown = computed(() =>
    delivery.value === null ? 0 : delivery.value.channels.sms.unknown + delivery.value.channels.email.unknown,
);
const totals = computed(() => {
    const sms = delivery.value?.channels.sms;
    const email = delivery.value?.channels.email;
    return Object.fromEntries(OUTCOMES.map(({ key }) => [key, (sms?.[key] ?? 0) + (email?.[key] ?? 0)])) as Record<
        (typeof OUTCOMES)[number]['key'],
        number
    >;
});
const retrySeconds = computed(() => Math.round(nextPollDelay(POLL_MS, failures.value) / 1000));

function matches(message: DeliveryMessage, key: Filter): boolean {
    if (variantFilter.value !== 'all' && message.variant !== variantFilter.value) {
        return false;
    }
    switch (key) {
        case 'problems':
            return ['failed', 'unknown', 'retrying', 'skipped'].includes(message.status);
        case 'open':
            return ['queued', 'sending', 'retrying'].includes(message.status);
        case 'sent':
            return message.status === 'sent';
        default:
            return true;
    }
}

const shown = computed(() => (delivery.value?.messages ?? []).filter((message) => matches(message, filter.value)));

function count(key: Filter): number {
    return (delivery.value?.messages ?? []).filter((message) => matches(message, key)).length;
}

function share(part: number, whole: number): number {
    return whole === 0 ? 0 : Math.round((part / whole) * 100);
}

function channelPercent(counts: Pick<ChannelCounts, 'total' | 'pending'>): number {
    return share(counts.total - counts.pending, counts.total);
}

/** "84%" of a variant's messages that were sent, for comparing the two at a glance. */
function sentRate(counts: VariantCounts | Omit<ChannelCounts, 'calls' | 'rate_limited'>): string {
    return counts.total === 0 ? '–' : `%${share(counts.sent, counts.total)}`;
}

function detail(message: DeliveryMessage): string {
    if (message.status === 'skipped') {
        return SKIP_TEXT[message.skip_reason ?? ''] ?? message.skip_reason ?? '';
    }
    if (message.status === 'retrying' && message.next_attempt_at !== null) {
        return `${message.last_error ?? ''} · sonraki deneme ${time(message.next_attempt_at)}`;
    }
    if (message.status === 'sent') {
        return message.provider_message_id ?? '';
    }
    // Unknown after a skip: the channel may no longer be used, and an earlier call's outcome was never learned.
    const skipped = message.skip_reason === null ? '' : `${SKIP_TEXT[message.skip_reason] ?? message.skip_reason}; `;
    return skipped + (message.last_error ?? '');
}

function reasonText(reason: DeliveryReason): string {
    if (reason.status === 'skipped' && reason.skip_reason !== null) {
        return SKIP_TEXT[reason.skip_reason] ?? reason.skip_reason;
    }
    return reason.reason ?? 'Neden kaydedilmedi.';
}

function time(value: string | Date): string {
    return new Date(value).toLocaleTimeString('tr-TR');
}

onMounted(() => void refresh());
onBeforeUnmount(dispose);
</script>

<template>
    <main class="mx-auto max-w-6xl space-y-6 px-4 py-6 sm:px-6 sm:py-8 lg:px-8">
        <nav class="flex flex-wrap items-center gap-1.5 text-sm text-ink-muted" aria-label="Konum">
            <RouterLink to="/campaigns" class="hover:text-ink">Kampanyalar</RouterLink>
            <AppIcon name="chevron" class="size-3.5" />
            <RouterLink :to="{ name: 'campaign', params: { id } }" class="hover:text-ink"
                >Kampanya #{{ id }}</RouterLink
            >
            <AppIcon name="chevron" class="size-3.5" />
            <span class="text-ink">Gönderim</span>
            <button type="button" data-testid="refresh" class="btn btn-secondary btn-small ml-auto" @click="refresh">
                <AppIcon name="refresh" /> Şimdi yenile
            </button>
        </nav>

        <StateMessage
            v-if="loadError"
            data-testid="load-error"
            kind="error"
            :title="loadError"
            detail="Adresi kontrol edin ya da kampanyalar listesinden açın."
        />
        <StateMessage
            v-else-if="!delivery && pollError"
            kind="error"
            title="Gönderim durumu alınamadı."
            :detail="`${pollError} ${retrySeconds} sn sonra yeniden denenecek.`"
            retry-label="Şimdi dene"
            @retry="refresh"
        />
        <StateMessage v-else-if="!delivery" kind="loading" title="Gönderim durumu yükleniyor…" />

        <template v-if="delivery">
            <header class="space-y-2">
                <div class="flex flex-wrap items-center gap-3">
                    <h1 class="page-title">Kampanya #{{ delivery.campaign.id }} gönderimi</h1>
                    <span class="badge" :class="STATE_TONE[delivery.state]">{{ STATE_TEXT[delivery.state] }}</span>
                    <span v-if="delivery.campaign.ab_test" class="badge bg-variant-a-soft text-variant-a"
                        ><AppIcon name="split" class="size-3.5" /> A/B testi</span
                    >
                </div>
                <p class="max-w-3xl text-sm leading-relaxed text-ink-soft">{{ delivery.campaign.brief }}</p>
                <p v-if="delivery.campaign.approved_at" class="hint">
                    Revizyon {{ delivery.campaign.approved_revision }} onaylandı:
                    {{ new Date(delivery.campaign.approved_at).toLocaleString('tr-TR') }}
                    <template v-if="delivery.finished_at">
                        · son mesaj: {{ new Date(delivery.finished_at).toLocaleString('tr-TR') }}
                    </template>
                </p>
            </header>

            <section
                data-testid="delivery-state"
                :data-state="delivery.state"
                :data-total="delivery.total"
                :data-pending="delivery.pending"
                class="card space-y-5"
            >
                <div class="flex flex-wrap items-baseline justify-between gap-2">
                    <h2 class="card-title">{{ STATE_TEXT[delivery.state] }}</h2>
                    <p
                        data-testid="polling"
                        :data-active="polling ? 'true' : 'false'"
                        class="hint flex items-center gap-1.5"
                    >
                        <span
                            class="inline-block size-2 rounded-full"
                            :class="polling ? 'animate-pulse bg-accent motion-reduce:animate-none' : 'bg-line-strong'"
                            aria-hidden="true"
                        ></span>
                        <template v-if="polling">Canlı izleniyor ({{ POLL_MS / 1000 }} sn'de bir).</template>
                        <template v-else>İzleme durdu: değişecek bir şey kalmadı.</template>
                        <template v-if="updatedAt"> Son güncelleme {{ time(updatedAt) }}.</template>
                    </p>
                </div>

                <div
                    v-if="delivery.campaign.scheduled_for"
                    data-testid="schedule"
                    :data-scheduled-for="delivery.campaign.scheduled_for"
                    class="flex flex-wrap items-start gap-3 rounded-xl border p-4"
                    :class="
                        delivery.state === 'scheduled'
                            ? 'border-variant-a/30 bg-variant-a-soft/60 text-ink'
                            : 'border-line bg-paper text-ink-soft'
                    "
                >
                    <AppIcon name="clock" class="mt-0.5 size-5 text-variant-a" />
                    <div class="min-w-0 flex-1 space-y-1.5">
                        <p class="text-sm">
                            Planlanan gönderim:
                            <strong data-testid="schedule-time">{{
                                formatInZone(delivery.campaign.scheduled_for, zone)
                            }}</strong>
                            <span class="text-ink-muted"> · </span>
                            <span data-testid="schedule-zone">{{
                                zoneLabel(new Date(delivery.campaign.scheduled_for), zone)
                            }}</span>
                        </p>
                        <p v-if="delivery.state === 'scheduled'" class="text-xs text-ink-soft">
                            O saate kadar hiçbir mesaj gönderilmez; izin ve adresler gönderim anında yeniden kontrol
                            edilir. 60 dakikalık gönderim süresi planlanan saatte başlar<template
                                v-if="delivery.deadline_at"
                                >, bitişi {{ formatInZone(delivery.deadline_at, zone) }}</template
                            >.
                        </p>
                        <p
                            v-else-if="delivery.campaign.schedule_cancelled_at"
                            data-testid="schedule-cancelled"
                            class="text-xs"
                        >
                            Plan {{ formatInZone(delivery.campaign.schedule_cancelled_at, zone) }} tarihinde, saati
                            gelmeden iptal edildi; hiçbir mesaj gönderilmedi.
                        </p>
                        <p
                            v-if="cancelNotice"
                            data-testid="cancel-notice"
                            :data-kind="cancelNotice.kind"
                            class="text-xs"
                            :class="cancelNotice.kind === 'error' ? 'text-red-800' : 'text-ink-soft'"
                            role="status"
                        >
                            {{ cancelNotice.message }}
                        </p>
                    </div>
                    <button
                        v-if="delivery.state === 'scheduled'"
                        type="button"
                        data-testid="cancel-schedule"
                        class="btn btn-secondary btn-small"
                        :disabled="cancelling"
                        @click="cancelOpen = true"
                    >
                        <AppIcon name="x" /> {{ cancelling ? 'İptal ediliyor…' : 'Planı iptal et' }}
                    </button>
                </div>

                <template v-if="delivery.total > 0">
                    <div class="space-y-2">
                        <div class="flex items-baseline justify-between gap-2">
                            <p class="text-sm text-ink-soft">
                                <strong class="text-2xl font-semibold text-ink tabular-nums">{{ finished }}</strong>
                                / {{ delivery.total }} mesaj sonuçlandı
                            </p>
                            <span class="text-sm font-medium text-ink tabular-nums">%{{ percent }}</span>
                        </div>
                        <div
                            class="bar h-2.5"
                            role="progressbar"
                            :aria-valuenow="percent"
                            aria-valuemin="0"
                            aria-valuemax="100"
                            aria-label="Sonuçlanan mesajlar"
                        >
                            <div
                                class="h-full rounded-full bg-accent transition-all motion-reduce:transition-none"
                                :style="{ width: `${percent}%` }"
                            ></div>
                        </div>
                    </div>
                    <dl class="grid grid-cols-2 gap-2 sm:grid-cols-5" data-testid="delivery-totals">
                        <div v-for="outcome in OUTCOMES" :key="outcome.key" class="stat">
                            <dt>{{ outcome.label }}</dt>
                            <dd :class="totals[outcome.key] > 0 ? outcome.tone : 'text-ink-muted'">
                                {{ totals[outcome.key] }}
                            </dd>
                        </div>
                    </dl>
                </template>

                <p
                    v-if="pollError"
                    data-testid="poll-error"
                    class="notice flex flex-wrap items-center gap-2 border-amber-300 bg-amber-50 text-amber-900"
                    role="status"
                >
                    <span class="grow">
                        Son durum alınamadı ({{ pollError }}); {{ retrySeconds }} sn sonra yeniden denenecek.
                        Gösterilen, bilinen son durum.
                    </span>
                    <button type="button" class="btn btn-secondary btn-small" @click="refresh">Şimdi dene</button>
                </p>
                <p
                    v-if="unknown > 0"
                    data-testid="unknown-warning"
                    class="notice border-amber-300 bg-amber-50 text-amber-900"
                >
                    {{ unknown }} mesajın sağlayıcıya ulaşıp ulaşmadığı öğrenilemedi. Bu mesajlar ulaşmış olabilir;
                    ikinci kez gönderme riski alınmadığı için "sonuç bilinmiyor" olarak bırakıldı.
                </p>
            </section>

            <section
                v-if="delivery.variants && delivery.total > 0"
                data-testid="variants"
                class="space-y-3"
                aria-labelledby="variants-title"
            >
                <div class="flex flex-wrap items-baseline justify-between gap-2">
                    <h2 id="variants-title" class="card-title">Varyantlara göre sonuçlar</h2>
                    <p class="hint">
                        Teslim sonuçlarıdır; mock provider açılma ya da tıklama bildirmediği için kazanan belirtilmez.
                    </p>
                </div>
                <div class="grid gap-4 md:grid-cols-2">
                    <article
                        v-for="key in VARIANT_KEYS"
                        :key="key"
                        :data-testid="`variant-${key}`"
                        :data-people="delivery.variants[key].people"
                        :data-total="delivery.variants[key].total"
                        :data-sent="delivery.variants[key].sent"
                        class="card min-w-0 space-y-4 border-t-4"
                        :class="key === 'a' ? 'border-t-variant-a' : 'border-t-variant-b'"
                    >
                        <div class="flex items-center gap-2.5">
                            <span class="variant-dot size-6" :class="key === 'a' ? 'bg-variant-a' : 'bg-variant-b'">{{
                                key.toUpperCase()
                            }}</span>
                            <h3 class="font-semibold">Varyant {{ key.toUpperCase() }}</h3>
                            <span class="ml-auto text-sm text-ink-soft tabular-nums"
                                >{{ delivery.variants[key].people }} kişi ·
                                {{ delivery.variants[key].total }} mesaj</span
                            >
                        </div>
                        <div v-if="delivery.variants[key].texts" class="space-y-1.5 rounded-lg bg-paper p-3 text-sm">
                            <p class="line-clamp-2 text-ink">{{ delivery.variants[key].texts?.sms.text }}</p>
                            <p class="line-clamp-1 text-ink-soft">
                                <span class="text-ink-muted">Konu:</span>
                                {{ delivery.variants[key].texts?.email.subject }}
                            </p>
                        </div>
                        <div class="space-y-1.5">
                            <div class="flex items-baseline justify-between text-sm">
                                <span class="text-ink-soft">Gönderilen</span>
                                <strong class="text-lg tabular-nums">{{ sentRate(delivery.variants[key]) }}</strong>
                            </div>
                            <div class="bar" aria-hidden="true">
                                <div
                                    class="h-full rounded-full transition-all motion-reduce:transition-none"
                                    :class="key === 'a' ? 'bg-variant-a' : 'bg-variant-b'"
                                    :style="{
                                        width: `${share(delivery.variants[key].sent, delivery.variants[key].total)}%`,
                                    }"
                                ></div>
                            </div>
                        </div>
                        <div
                            class="overflow-x-auto"
                            tabindex="0"
                            role="region"
                            :aria-label="`Varyant ${key.toUpperCase()} kanal sonuçları`"
                        >
                            <table class="w-full min-w-[30rem] text-sm">
                                <caption class="sr-only">
                                    Varyant
                                    {{
                                        key.toUpperCase()
                                    }}, kanal bazında
                                </caption>
                                <thead class="text-left text-xs text-ink-muted">
                                    <tr>
                                        <th scope="col" class="py-1 font-medium">Kanal</th>
                                        <th
                                            v-for="outcome in OUTCOMES"
                                            :key="outcome.key"
                                            scope="col"
                                            class="py-1 pl-3 text-right font-medium"
                                        >
                                            {{ outcome.label }}
                                        </th>
                                    </tr>
                                </thead>
                                <tbody class="tabular-nums">
                                    <tr v-for="channel in CHANNELS" :key="channel.key" class="border-t border-line">
                                        <th scope="row" class="py-1.5 text-left font-medium whitespace-nowrap">
                                            {{ channel.label }}
                                        </th>
                                        <td
                                            v-for="outcome in OUTCOMES"
                                            :key="outcome.key"
                                            class="py-1.5 pl-3 text-right"
                                            :class="
                                                delivery.variants[key].channels[channel.key][outcome.key] > 0
                                                    ? outcome.tone
                                                    : 'text-ink-muted'
                                            "
                                        >
                                            {{ delivery.variants[key].channels[channel.key][outcome.key] }}
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </article>
                </div>
            </section>

            <section v-if="delivery.total > 0" class="grid gap-4 md:grid-cols-2" aria-label="Kanal bazında gönderim">
                <article
                    v-for="channel in CHANNELS"
                    :key="channel.key"
                    :data-testid="`channel-${channel.key}`"
                    :data-total="delivery.channels[channel.key].total"
                    :data-sent="delivery.channels[channel.key].sent"
                    class="card space-y-4"
                >
                    <div class="flex items-center gap-2">
                        <AppIcon :name="channel.icon" class="text-ink-muted" />
                        <h2 class="card-title">{{ channel.label }}</h2>
                        <span class="ml-auto text-sm text-ink-soft tabular-nums"
                            >{{ delivery.channels[channel.key].sent }} /
                            {{ delivery.channels[channel.key].total }} gönderildi</span
                        >
                    </div>
                    <div class="bar" aria-hidden="true">
                        <div
                            class="h-full rounded-full bg-accent transition-all motion-reduce:transition-none"
                            :style="{ width: `${channelPercent(delivery.channels[channel.key])}%` }"
                        ></div>
                    </div>
                    <dl class="grid grid-cols-3 gap-x-3 gap-y-2 text-sm">
                        <div v-for="item in CHANNEL_DETAILS" :key="item.key" :title="item.title">
                            <dt class="text-xs text-ink-muted">{{ item.label }}</dt>
                            <dd
                                :data-count="item.key"
                                class="font-medium tabular-nums"
                                :class="{
                                    'text-red-700': item.key === 'failed' && delivery.channels[channel.key].failed > 0,
                                    'text-amber-700':
                                        (item.key === 'unknown' || item.key === 'rate_limited') &&
                                        delivery.channels[channel.key][item.key] > 0,
                                }"
                            >
                                {{ delivery.channels[channel.key][item.key] }}
                            </dd>
                        </div>
                    </dl>
                </article>
            </section>

            <div v-if="delivery.reasons.length || delivery.reconciliation" class="grid gap-4 lg:grid-cols-2">
                <section v-if="delivery.reasons.length" data-testid="delivery-reasons" class="card space-y-3">
                    <h2 class="card-title">Gönderilemeyenlerin nedenleri</h2>
                    <ul class="space-y-2 text-sm">
                        <li
                            v-for="reason in delivery.reasons"
                            :key="`${reason.channel}-${reason.status}-${reason.skip_reason}-${reason.reason}`"
                            class="flex items-start gap-2"
                        >
                            <span class="badge shrink-0" :class="STATUS_TONE[reason.status]">
                                {{ reason.count }} × {{ STATUS_TEXT[reason.status] }}
                            </span>
                            <span class="min-w-0 break-words">
                                <span class="font-medium">{{ CHANNEL_TEXT[reason.channel] }}:</span>
                                {{ reasonText(reason) }}
                            </span>
                        </li>
                    </ul>
                </section>

                <section
                    v-if="delivery.reconciliation"
                    data-testid="reconciliation"
                    :data-mismatches="delivery.reconciliation.mismatches ?? 'unknown'"
                    class="card space-y-3"
                >
                    <h2 class="card-title">Provider kayıtlarıyla karşılaştırma</h2>
                    <p v-if="delivery.reconciliation.error" class="notice border-amber-300 bg-amber-50 text-amber-900">
                        Karşılaştırma yapılamadı: {{ delivery.reconciliation.error }}
                    </p>
                    <p
                        v-else-if="delivery.reconciliation.mismatches === 0"
                        class="notice flex items-center gap-2 border-accent/25 bg-accent-soft text-accent-strong"
                    >
                        <AppIcon name="check" />
                        <span>
                            Uyuşmazlık yok: provider'ın kabul ettiği
                            {{ delivery.reconciliation.provider_accepted }} mesaj, bizim kayıtlarımızla aynı.
                        </span>
                    </p>
                    <p v-else class="notice border-red-200 bg-red-50 text-red-900">
                        {{ delivery.reconciliation.mismatches }} uyuşmazlık var. Yerel kayıtlar değiştirilmedi;
                        aşağıdaki mesajları inceleyin.
                    </p>
                    <ul v-if="delivery.reconciliation.issues.length" class="space-y-1.5 text-sm">
                        <li
                            v-for="issue in delivery.reconciliation.issues"
                            :key="`${issue.channel}-${issue.message_id}-${issue.provider_message_id}`"
                            data-testid="reconciliation-issue"
                            :data-type="issue.type"
                            class="flex flex-wrap items-center gap-2"
                        >
                            <span
                                class="badge"
                                :class="
                                    issue.severity === 'mismatch' ? 'bg-red-100 text-red-900' : 'bg-paper text-ink-soft'
                                "
                            >
                                {{ issue.severity === 'mismatch' ? 'Uyuşmazlık' : 'Not' }}
                            </span>
                            <span>{{ CHANNEL_TEXT[issue.channel] }}</span>
                            <span v-if="issue.recipient_name" class="font-medium">{{ issue.recipient_name }}</span>
                            <span class="text-ink-soft">{{ ISSUE_TEXT[issue.type] }}</span>
                        </li>
                    </ul>
                    <p class="hint">
                        Kontrol: {{ new Date(delivery.reconciliation.checked_at).toLocaleString('tr-TR') }}. Provider'ın
                        kabul ettiği mesajların listesi bizim mesajlarımızla karşılaştırılır.
                    </p>
                </section>
            </div>

            <section v-if="delivery.messages.length" class="space-y-3" aria-labelledby="messages-title">
                <div class="flex flex-wrap items-end justify-between gap-3">
                    <div>
                        <h2 id="messages-title" class="card-title">Mesajlar</h2>
                        <p class="hint">
                            Sorunlu olanlar önce; en fazla {{ delivery.messages.length }} mesaj gösteriliyor.
                        </p>
                    </div>
                    <div class="flex flex-wrap items-center gap-2">
                        <div v-if="delivery.campaign.ab_test" class="tabs" role="group" aria-label="Varyant filtresi">
                            <button
                                v-for="item in VARIANT_FILTERS"
                                :key="item"
                                type="button"
                                class="tab py-1 text-xs"
                                :aria-selected="variantFilter === item"
                                :aria-pressed="variantFilter === item"
                                @click="variantFilter = item"
                            >
                                {{ item === 'all' ? 'İki varyant' : `Varyant ${item.toUpperCase()}` }}
                            </button>
                        </div>
                        <div class="tabs" role="group" aria-label="Mesaj filtresi">
                            <button
                                v-for="item in FILTERS"
                                :key="item.key"
                                type="button"
                                class="tab py-1 text-xs"
                                :aria-selected="filter === item.key"
                                :aria-pressed="filter === item.key"
                                @click="filter = item.key"
                            >
                                {{ item.label }} <span class="text-ink-muted tabular-nums">{{ count(item.key) }}</span>
                            </button>
                        </div>
                    </div>
                </div>
                <p v-if="shown.length === 0" class="hint rounded-xl border border-dashed border-line-strong p-4">
                    Bu filtrede mesaj yok.
                </p>
                <ul v-else class="divide-y divide-line overflow-hidden rounded-xl border border-line bg-white text-sm">
                    <li
                        v-for="message in shown"
                        :key="message.id"
                        data-testid="message-row"
                        :data-channel="message.channel"
                        :data-status="message.status"
                        :data-address="message.address"
                        :data-variant="message.variant ?? undefined"
                        :data-language="message.language ?? undefined"
                        class="px-4 py-3"
                    >
                        <div class="flex flex-wrap items-center gap-x-3 gap-y-1">
                            <AppIcon :name="message.channel === 'sms' ? 'sms' : 'mail'" class="text-ink-muted" />
                            <span class="font-medium">{{ message.recipient_name }}</span>
                            <span class="min-w-0 truncate text-ink-muted">{{ message.address }}</span>
                            <span
                                v-if="message.variant"
                                class="variant-dot"
                                :class="message.variant === 'a' ? 'bg-variant-a' : 'bg-variant-b'"
                                :title="`Varyant ${message.variant.toUpperCase()}`"
                                >{{ message.variant.toUpperCase() }}</span
                            >
                            <span
                                v-if="message.language"
                                class="lang-code"
                                :title="message.language === 'en' ? 'İngilizce yazıldı' : 'Türkçe yazıldı'"
                                >{{ message.language.toUpperCase() }}</span
                            >
                            <span class="ml-auto flex items-center gap-2">
                                <span
                                    class="hint tabular-nums"
                                    :title="`Toplam ${message.attempts} gönderim denemesi; doğrudan 429 yanıtları deneme hakkından düşmez.`"
                                    data-testid="message-attempts"
                                >
                                    {{ message.counted_attempts }} deneme
                                    <template v-if="message.rate_limited_attempts">
                                        · {{ message.rate_limited_attempts }} kez 429
                                    </template>
                                </span>
                                <span class="badge" :class="STATUS_TONE[message.status]">
                                    {{ STATUS_TEXT[message.status] }}
                                </span>
                            </span>
                        </div>
                        <button
                            type="button"
                            class="mt-1.5 block w-full space-y-0.5 rounded-md text-left focus-visible:outline-2 focus-visible:outline-accent"
                            :aria-expanded="expanded.has(message.id)"
                            :title="expanded.has(message.id) ? 'Kısalt' : 'Tamamını göster'"
                            @click="toggle(message.id)"
                        >
                            <span
                                v-if="message.subject"
                                data-testid="message-subject"
                                class="font-medium break-words text-ink"
                                :class="expanded.has(message.id) ? 'block' : 'line-clamp-1'"
                                >{{ message.subject }}</span
                            >
                            <span
                                data-testid="message-body"
                                class="break-words text-ink-soft"
                                :class="expanded.has(message.id) ? 'block whitespace-pre-wrap' : 'line-clamp-1'"
                                >{{ message.body }}</span
                            >
                        </button>
                        <p v-if="detail(message)" class="mt-1 text-xs break-words text-ink-muted">
                            {{ detail(message) }}
                        </p>
                    </li>
                </ul>
            </section>
        </template>
        <ConfirmDialog
            id="cancel-dialog"
            :open="cancelOpen"
            title="Planlanan gönderim iptal edilsin mi?"
            confirm-label="Planı iptal et"
            cancel-label="Planı koru"
            :disabled="delivery?.state !== 'scheduled'"
            @cancel="cancelOpen = false"
            @confirm="confirmCancel"
        >
            <p>Hiçbir mesaj gönderilmeyecek. Bu kampanya yeniden planlanamaz.</p>
            <p v-if="delivery?.state !== 'scheduled'" class="text-red-700" role="alert">
                Gönderimin durumu değişti; artık bu pencereden iptal edilemez.
            </p>
        </ConfirmDialog>
    </main>
</template>
