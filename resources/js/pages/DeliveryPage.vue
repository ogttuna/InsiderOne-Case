<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { RouterLink } from 'vue-router';
import StateMessage from '@/components/StateMessage.vue';
import { POLL_MS, useDelivery } from '@/composables/useDelivery';
import { CHANNEL_TEXT, ISSUE_TEXT, SKIP_TEXT, STATUS_TEXT, STATUS_TONE } from '@/lib/delivery';
import { nextPollDelay } from '@/lib/polling';
import { browserTimeZone, formatInZone, zoneLabel } from '@/lib/schedule';
import type { ChannelCounts, DeliveryMessage, DeliveryReason, DeliveryState } from '@/types/delivery';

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

function confirmCancel(): void {
    if (
        window.confirm(
            'Planlanan gönderim iptal edilsin mi? Hiçbir mesaj gönderilmez; bu kampanya yeniden planlanamaz.',
        )
    ) {
        void cancelSchedule();
    }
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
    draft: 'bg-stone-200 text-stone-700',
    not_sent: 'bg-stone-200 text-stone-700',
    scheduled: 'bg-indigo-100 text-indigo-900',
    cancelled: 'bg-stone-200 text-stone-700',
    sending: 'bg-sky-100 text-sky-900',
    done: 'bg-emerald-100 text-emerald-900',
};

const CHANNELS = [
    { key: 'sms', label: 'SMS' },
    { key: 'email', label: 'E-posta' },
] as const;

const COLUMNS: { key: keyof ChannelCounts; label: string; title?: string }[] = [
    { key: 'total', label: 'Toplam' },
    { key: 'sent', label: 'Gönderildi' },
    { key: 'pending', label: 'Bekliyor' },
    { key: 'skipped', label: 'Atlandı' },
    { key: 'failed', label: 'Başarısız' },
    { key: 'unknown', label: 'Sonuç bilinmiyor' },
    { key: 'retried', label: 'Yeniden denenen', title: 'Birden fazla denemesi olan mesaj' },
    { key: 'calls', label: 'Provider çağrısı', title: 'Gönderim ve durum sorgusu çağrıları' },
    { key: 'rate_limited', label: '429', title: "Provider'ın 'yavaşla' (429) yanıtı" },
];

type Filter = 'all' | 'problems' | 'sent' | 'open';

const FILTERS: { key: Filter; label: string }[] = [
    { key: 'all', label: 'Tümü' },
    { key: 'problems', label: 'Sorunlu' },
    { key: 'open', label: 'Bekleyen' },
    { key: 'sent', label: 'Gönderildi' },
];

const filter = ref<Filter>('all');
/** Messages whose full text is open; the list shows two lines of each otherwise. */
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
const retrySeconds = computed(() => Math.round(nextPollDelay(POLL_MS, failures.value) / 1000));

function matches(message: DeliveryMessage, key: Filter): boolean {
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

function channelPercent(counts: ChannelCounts): number {
    return counts.total === 0 ? 0 : Math.round(((counts.total - counts.pending) / counts.total) * 100);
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
    <main class="mx-auto max-w-6xl space-y-6 px-4 py-6 sm:py-8">
        <nav class="flex flex-wrap items-center gap-x-4 gap-y-2 text-sm" aria-label="Sayfa">
            <RouterLink :to="{ name: 'campaign', params: { id } }" class="link">← Kampanya #{{ id }}</RouterLink>
            <button type="button" data-testid="refresh" class="btn btn-secondary btn-small ml-auto" @click="refresh">
                Şimdi yenile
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
                    <h1 class="text-2xl font-semibold tracking-tight">
                        Gönderim · Kampanya #{{ delivery.campaign.id }}
                    </h1>
                    <span class="badge" :class="STATE_TONE[delivery.state]">{{ STATE_TEXT[delivery.state] }}</span>
                </div>
                <p class="max-w-3xl text-sm text-stone-700">
                    <span class="mr-1 text-stone-500">Brief:</span>{{ delivery.campaign.brief }}
                </p>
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
                class="card space-y-4"
            >
                <div class="flex flex-wrap items-baseline justify-between gap-2">
                    <h2 class="card-title">{{ STATE_TEXT[delivery.state] }}</h2>
                    <p data-testid="polling" :data-active="polling ? 'true' : 'false'" class="hint">
                        <span
                            v-if="polling"
                            class="mr-1 inline-block size-2 animate-pulse rounded-full bg-sky-500"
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
                    class="notice space-y-2"
                    :class="
                        delivery.state === 'scheduled'
                            ? 'border-indigo-200 bg-indigo-50 text-indigo-950'
                            : 'border-stone-200 bg-stone-50 text-stone-800'
                    "
                >
                    <p>
                        Planlanan gönderim:
                        <strong data-testid="schedule-time">{{
                            formatInZone(delivery.campaign.scheduled_for, zone)
                        }}</strong>
                        ·
                        <span data-testid="schedule-zone">{{
                            zoneLabel(new Date(delivery.campaign.scheduled_for), zone)
                        }}</span>
                    </p>
                    <p v-if="delivery.state === 'scheduled'" class="text-xs">
                        O saate kadar hiçbir mesaj gönderilmez; izin ve adresler gönderim anında yeniden kontrol edilir.
                        60 dakikalık gönderim süresi planlanan saatte başlar<template v-if="delivery.deadline_at"
                            >, bitişi {{ formatInZone(delivery.deadline_at, zone) }}</template
                        >.
                    </p>
                    <p
                        v-else-if="delivery.campaign.schedule_cancelled_at"
                        data-testid="schedule-cancelled"
                        class="text-xs"
                    >
                        Plan {{ formatInZone(delivery.campaign.schedule_cancelled_at, zone) }} tarihinde, saati gelmeden
                        iptal edildi; hiçbir mesaj gönderilmedi.
                    </p>
                    <button
                        v-if="delivery.state === 'scheduled'"
                        type="button"
                        data-testid="cancel-schedule"
                        class="btn btn-secondary btn-small"
                        :disabled="cancelling"
                        @click="confirmCancel"
                    >
                        {{ cancelling ? 'İptal ediliyor…' : 'Planı iptal et' }}
                    </button>
                    <p
                        v-if="cancelNotice"
                        data-testid="cancel-notice"
                        :data-kind="cancelNotice.kind"
                        class="text-xs"
                        :class="cancelNotice.kind === 'error' ? 'text-red-800' : 'text-stone-700'"
                        role="status"
                    >
                        {{ cancelNotice.message }}
                    </p>
                </div>

                <template v-if="delivery.total > 0">
                    <div
                        class="h-2.5 overflow-hidden rounded-full bg-stone-200"
                        role="progressbar"
                        :aria-valuenow="percent"
                        aria-valuemin="0"
                        aria-valuemax="100"
                        aria-label="Sonuçlanan mesajlar"
                    >
                        <div
                            class="h-full rounded-full bg-emerald-600 transition-all"
                            :style="{ width: `${percent}%` }"
                        ></div>
                    </div>
                    <p class="text-sm text-stone-700">
                        {{ delivery.total }} mesajın {{ finished }} tanesi sonuçlandı ({{ percent }}%).
                    </p>
                    <div class="grid gap-3 sm:grid-cols-2">
                        <div v-for="channel in CHANNELS" :key="channel.key" class="stat space-y-1.5">
                            <div class="flex items-baseline justify-between text-sm">
                                <span class="font-medium">{{ channel.label }}</span>
                                <span class="tabular-nums text-stone-600">
                                    {{ delivery.channels[channel.key].sent }} /
                                    {{ delivery.channels[channel.key].total }} gönderildi
                                </span>
                            </div>
                            <div class="h-1.5 overflow-hidden rounded-full bg-stone-200" aria-hidden="true">
                                <div
                                    class="h-full rounded-full bg-emerald-600 transition-all"
                                    :style="{ width: `${channelPercent(delivery.channels[channel.key])}%` }"
                                ></div>
                            </div>
                        </div>
                    </div>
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

            <section v-if="delivery.total > 0" class="card overflow-x-auto p-0 sm:p-0">
                <table class="w-full min-w-[44rem] text-sm">
                    <caption class="sr-only">
                        Kanal bazında gönderim
                    </caption>
                    <thead class="bg-stone-50 text-left text-xs text-stone-500">
                        <tr>
                            <th scope="col" class="px-4 py-2.5 font-medium">Kanal</th>
                            <th
                                v-for="column in COLUMNS"
                                :key="column.key"
                                scope="col"
                                class="px-3 py-2.5 text-right font-medium"
                                :title="column.title"
                            >
                                {{ column.label }}
                            </th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr
                            v-for="channel in CHANNELS"
                            :key="channel.key"
                            :data-testid="`channel-${channel.key}`"
                            :data-total="delivery.channels[channel.key].total"
                            :data-sent="delivery.channels[channel.key].sent"
                            class="border-t border-stone-200"
                        >
                            <th scope="row" class="px-4 py-2.5 text-left font-medium whitespace-nowrap">
                                {{ channel.label }}
                            </th>
                            <td
                                v-for="column in COLUMNS"
                                :key="column.key"
                                :data-count="column.key"
                                class="px-3 py-2.5 text-right tabular-nums"
                                :class="{
                                    'font-medium text-red-700':
                                        column.key === 'failed' && delivery.channels[channel.key].failed > 0,
                                    'font-medium text-amber-700':
                                        (column.key === 'unknown' || column.key === 'rate_limited') &&
                                        delivery.channels[channel.key][column.key] > 0,
                                }"
                            >
                                {{ delivery.channels[channel.key][column.key] }}
                            </td>
                        </tr>
                    </tbody>
                </table>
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
                        class="notice border-emerald-200 bg-emerald-50 text-emerald-900"
                    >
                        Uyuşmazlık yok: provider'ın kabul ettiği
                        {{ delivery.reconciliation.provider_accepted }} mesaj, bizim kayıtlarımızla aynı.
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
                                    issue.severity === 'mismatch'
                                        ? 'bg-red-100 text-red-900'
                                        : 'bg-stone-200 text-stone-700'
                                "
                            >
                                {{ issue.severity === 'mismatch' ? 'Uyuşmazlık' : 'Not' }}
                            </span>
                            <span>{{ CHANNEL_TEXT[issue.channel] }}</span>
                            <span v-if="issue.recipient_name" class="font-medium">{{ issue.recipient_name }}</span>
                            <span class="text-stone-600">{{ ISSUE_TEXT[issue.type] }}</span>
                        </li>
                    </ul>
                    <p class="hint">
                        Kontrol: {{ new Date(delivery.reconciliation.checked_at).toLocaleString('tr-TR') }}. Provider'ın
                        kabul ettiği mesajların listesi bizim mesajlarımızla karşılaştırılır.
                    </p>
                </section>
            </div>

            <section v-if="delivery.messages.length" class="space-y-3" aria-labelledby="messages-title">
                <div class="flex flex-wrap items-end justify-between gap-2">
                    <div>
                        <h2 id="messages-title" class="card-title">Mesajlar</h2>
                        <p class="hint">
                            Sorunlu olanlar önce; en fazla {{ delivery.messages.length }} mesaj gösteriliyor.
                        </p>
                    </div>
                    <div class="flex flex-wrap gap-1" role="group" aria-label="Mesaj filtresi">
                        <button
                            v-for="item in FILTERS"
                            :key="item.key"
                            type="button"
                            class="btn btn-small"
                            :class="filter === item.key ? 'btn-primary' : 'btn-secondary'"
                            :aria-pressed="filter === item.key"
                            @click="filter = item.key"
                        >
                            {{ item.label }} ({{ count(item.key) }})
                        </button>
                    </div>
                </div>
                <p v-if="shown.length === 0" class="hint rounded-lg border border-dashed border-stone-300 p-4">
                    Bu filtrede mesaj yok.
                </p>
                <ul v-else class="divide-y divide-stone-200 rounded-xl border border-stone-200 bg-white text-sm">
                    <li
                        v-for="message in shown"
                        :key="message.id"
                        data-testid="message-row"
                        :data-channel="message.channel"
                        :data-status="message.status"
                        :data-address="message.address"
                        class="space-y-1.5 p-4"
                    >
                        <div class="flex flex-wrap items-center gap-x-3 gap-y-1">
                            <span class="font-medium">{{ message.recipient_name }}</span>
                            <span class="text-stone-500">
                                {{ CHANNEL_TEXT[message.channel] }} · {{ message.address }}
                            </span>
                            <span class="badge" :class="STATUS_TONE[message.status]">
                                {{ STATUS_TEXT[message.status] }}
                            </span>
                            <span class="hint">{{ message.attempts }} deneme</span>
                        </div>
                        <p v-if="detail(message)" class="text-xs break-words text-stone-600">{{ detail(message) }}</p>
                        <p v-if="message.subject" data-testid="message-subject" class="font-medium">
                            {{ message.subject }}
                        </p>
                        <p
                            data-testid="message-body"
                            class="whitespace-pre-wrap text-stone-800"
                            :class="{ 'line-clamp-2': !expanded.has(message.id) }"
                        >
                            {{ message.body }}
                        </p>
                        <button
                            v-if="message.body.length > 120 || message.body.includes('\n')"
                            type="button"
                            class="link text-xs"
                            :aria-expanded="expanded.has(message.id)"
                            @click="toggle(message.id)"
                        >
                            {{ expanded.has(message.id) ? 'Kısalt' : 'Tamamını göster' }}
                        </button>
                    </li>
                </ul>
            </section>
        </template>
    </main>
</template>
