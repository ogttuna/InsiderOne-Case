<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted } from 'vue';
import { RouterLink } from 'vue-router';
import StateMessage from '@/components/StateMessage.vue';
import { SYSTEM_POLL_MS, useSystemStatus } from '@/composables/useSystemStatus';
import { CHANNEL_TEXT, ISSUE_TEXT, STATUS_TEXT } from '@/lib/delivery';
import { nextPollDelay } from '@/lib/polling';
import type { CheckStatus, Health } from '@/types/monitoring';

const {
    metrics,
    metricsError,
    metricsFailures,
    metricsUpdatedAt,
    health,
    healthError,
    healthFailures,
    healthUpdatedAt,
    refresh,
    dispose,
} = useSystemStatus();

const HEALTH_TEXT: Record<Health['status'], { title: string; detail: string; tone: string; dot: string }> = {
    ok: {
        title: 'Sistem sağlıklı',
        detail: 'Veritabanı yanıt veriyor, kuyruk işleniyor, gönderimde takılan bir şey yok.',
        tone: 'border-emerald-200 bg-emerald-50 text-emerald-950',
        dot: 'bg-emerald-500',
    },
    degraded: {
        title: 'Dikkat gerekiyor',
        detail: 'Uygulama çalışıyor ama gönderimde incelenmesi gereken bir durum var.',
        tone: 'border-amber-300 bg-amber-50 text-amber-950',
        dot: 'bg-amber-500',
    },
    unhealthy: {
        title: 'Sistem sağlıksız',
        detail: 'Uygulama işini yapamıyor; aşağıdaki kontrollere bakın.',
        tone: 'border-red-300 bg-red-50 text-red-950',
        dot: 'bg-red-500',
    },
};

const CHECKS = [
    { key: 'database', label: 'Veritabanı' },
    { key: 'queue', label: 'Kuyruk' },
    { key: 'delivery', label: 'Gönderim' },
] as const;

const CHECK_TONE: Record<CheckStatus, { text: string; tone: string }> = {
    ok: { text: 'Sorun yok', tone: 'bg-emerald-100 text-emerald-900' },
    warn: { text: 'Uyarı', tone: 'bg-amber-100 text-amber-900' },
    fail: { text: 'Hata', tone: 'bg-red-100 text-red-900' },
    unknown: { text: 'Bilinmiyor', tone: 'bg-stone-200 text-stone-700' },
};

const loading = computed(
    () => metrics.value === null && health.value === null && metricsError.value === null && healthError.value === null,
);
const metricsRetrySeconds = computed(() => retryIn(metricsFailures.value));
const healthRetrySeconds = computed(() => retryIn(healthFailures.value));
/** No current answer from the readiness check: the last one is shown only as what was known, and never in colour. */
const healthStale = computed(() => healthError.value !== null);

function retryIn(failures: number): number {
    return Math.round(nextPollDelay(SYSTEM_POLL_MS, failures, 30_000) / 1000);
}

function time(value: string | Date): string {
    return new Date(value).toLocaleTimeString('tr-TR');
}

function dateTime(value: string): string {
    return new Date(value).toLocaleString('tr-TR');
}

function seconds(value: number | null): string {
    if (value === null) {
        return '—';
    }
    return value < 120 ? `${value} sn` : `${Math.round(value / 60)} dk`;
}

function ratePercent(perSecond: number, limit: number): number {
    return limit === 0 ? 0 : Math.min(100, Math.round((perSecond / limit) * 100));
}

onMounted(() => void refresh());
onBeforeUnmount(dispose);
</script>

<template>
    <main class="mx-auto max-w-6xl space-y-6 px-4 py-6 sm:py-8">
        <header class="flex flex-wrap items-end justify-between gap-3">
            <div class="space-y-1">
                <h1 class="text-2xl font-semibold tracking-tight">Sistem durumu</h1>
                <p class="text-sm text-stone-600">
                    Tüm kampanyaların gönderim metrikleri ve hazır olma kontrolü; {{ SYSTEM_POLL_MS / 1000 }} sn'de bir
                    yenilenir.
                </p>
            </div>
            <div class="flex flex-wrap items-center gap-3 text-xs text-stone-500">
                <span v-if="metricsUpdatedAt">Metrikler {{ time(metricsUpdatedAt) }}</span>
                <span v-if="healthUpdatedAt">Sağlık {{ time(healthUpdatedAt) }}</span>
                <a href="/api/metrics" target="_blank" class="link">/api/metrics</a>
                <a href="/api/health" target="_blank" class="link">/api/health</a>
                <button type="button" class="btn btn-secondary btn-small" @click="refresh">Şimdi yenile</button>
            </div>
        </header>

        <StateMessage v-if="loading" kind="loading" title="Sistem durumu yükleniyor…" />

        <section
            v-if="healthStale"
            data-testid="system-health"
            data-status="unknown"
            :data-last-status="health?.status ?? ''"
            class="rounded-xl border border-stone-300 bg-stone-100 p-4 text-stone-900 sm:p-5"
            role="alert"
        >
            <div class="flex flex-wrap items-center gap-3">
                <span class="size-3 rounded-full bg-stone-400" aria-hidden="true"></span>
                <h2 class="text-lg font-semibold">Güncel duruma ulaşılamadı</h2>
                <span class="text-sm opacity-80">
                    {{ healthError }} {{ healthRetrySeconds }} sn sonra yeniden denenecek.
                </span>
                <button type="button" class="btn btn-secondary btn-small" @click="refresh">Şimdi dene</button>
            </div>
            <p v-if="health && healthUpdatedAt" data-testid="health-last-known" class="mt-2 text-sm text-stone-700">
                Son bilinen durum ({{ time(healthUpdatedAt) }}): {{ HEALTH_TEXT[health.status].title }}. Şu anki durum
                bu olmayabilir.
            </p>
        </section>

        <section
            v-else-if="health"
            data-testid="system-health"
            :data-status="health.status"
            class="rounded-xl border p-4 sm:p-5"
            :class="HEALTH_TEXT[health.status].tone"
        >
            <div class="flex flex-wrap items-center gap-3">
                <span class="size-3 rounded-full" :class="HEALTH_TEXT[health.status].dot" aria-hidden="true"></span>
                <h2 class="text-lg font-semibold">{{ HEALTH_TEXT[health.status].title }}</h2>
                <span class="text-sm opacity-80">{{ HEALTH_TEXT[health.status].detail }}</span>
            </div>
            <ul class="mt-4 grid gap-3 md:grid-cols-3">
                <li
                    v-for="check in CHECKS"
                    :key="check.key"
                    :data-testid="`check-${check.key}`"
                    :data-status="health.checks[check.key].status"
                    class="space-y-1.5 rounded-lg border border-white/60 bg-white/70 p-3 text-sm text-stone-800"
                >
                    <div class="flex items-center justify-between gap-2">
                        <span class="font-medium">{{ check.label }}</span>
                        <span class="badge" :class="CHECK_TONE[health.checks[check.key].status].tone">
                            {{ CHECK_TONE[health.checks[check.key].status].text }}
                        </span>
                    </div>
                    <p v-if="health.checks[check.key].message" class="text-xs">
                        {{ health.checks[check.key].message }}
                    </p>
                    <ul v-if="health.checks[check.key].problems?.length" class="list-disc space-y-0.5 pl-4 text-xs">
                        <li v-for="problem in health.checks[check.key].problems" :key="problem">{{ problem }}</li>
                    </ul>
                </li>
            </ul>
        </section>

        <p
            v-if="metricsError && metrics"
            data-testid="system-metrics-error"
            class="notice border-amber-300 bg-amber-50 text-amber-900"
            role="status"
        >
            Metrikler güncel değil: {{ metricsError }} Aşağıdakiler
            {{ metricsUpdatedAt ? time(metricsUpdatedAt) : '' }} itibarıyla bilinen son durum;
            {{ metricsRetrySeconds }} sn sonra yeniden denenecek.
        </p>
        <StateMessage
            v-else-if="metricsError && !metrics"
            data-testid="system-metrics-error"
            kind="error"
            title="Metrikler alınamadı."
            :detail="`${metricsError} ${metricsRetrySeconds} sn sonra yeniden denenecek.`"
            retry-label="Şimdi dene"
            @retry="refresh"
        />

        <template v-if="metrics">
            <section class="grid gap-4 md:grid-cols-2" aria-label="Kanallar">
                <article
                    v-for="(channel, key) in metrics.channels"
                    :key="key"
                    :data-testid="`system-channel-${key}`"
                    :data-rate-limited="channel.calls.rate_limited"
                    class="card space-y-4"
                >
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <h2 class="card-title">{{ CHANNEL_TEXT[key] }}</h2>
                        <span
                            v-if="channel.rate_limit.paused_until"
                            class="badge bg-amber-100 text-amber-900"
                            data-testid="channel-paused"
                        >
                            429 nedeniyle {{ time(channel.rate_limit.paused_until) }}'e kadar duraklatıldı
                        </span>
                    </div>

                    <dl class="grid grid-cols-2 gap-2 sm:grid-cols-3">
                        <div class="stat">
                            <dt>{{ STATUS_TEXT.sent }}</dt>
                            <dd>{{ channel.messages.sent }}</dd>
                        </div>
                        <div class="stat">
                            <dt>Bekleyen</dt>
                            <dd>{{ channel.messages.open }}</dd>
                        </div>
                        <div class="stat">
                            <dt>Yeniden denenen</dt>
                            <dd>{{ channel.retried_messages }}</dd>
                        </div>
                        <div class="stat">
                            <dt>{{ STATUS_TEXT.failed }}</dt>
                            <dd :class="{ 'text-red-700': channel.messages.failed > 0 }">
                                {{ channel.messages.failed }}
                            </dd>
                        </div>
                        <div class="stat">
                            <dt>{{ STATUS_TEXT.skipped }}</dt>
                            <dd>{{ channel.messages.skipped }}</dd>
                        </div>
                        <div class="stat">
                            <dt>{{ STATUS_TEXT.unknown }}</dt>
                            <dd :class="{ 'text-amber-700': channel.messages.unknown > 0 }">
                                {{ channel.messages.unknown }}
                            </dd>
                        </div>
                    </dl>

                    <div class="space-y-1.5">
                        <div class="flex items-baseline justify-between text-sm">
                            <span class="font-medium">Provider çağrı hızı</span>
                            <span class="tabular-nums">
                                {{ channel.calls.per_second_last_10s }} / sn
                                <span class="text-stone-500">(sınır {{ channel.rate_limit.per_second }})</span>
                            </span>
                        </div>
                        <div class="h-2 overflow-hidden rounded-full bg-stone-200" aria-hidden="true">
                            <div
                                class="h-full rounded-full bg-sky-600 transition-all"
                                :style="{
                                    width: `${ratePercent(channel.calls.per_second_last_10s, channel.rate_limit.per_second)}%`,
                                }"
                            ></div>
                        </div>
                        <p class="hint">
                            Son 10 sn ortalaması. Son 5 dakikada herhangi bir saniyedeki en yüksek:
                            <span class="font-medium text-stone-700 tabular-nums">
                                {{ channel.calls.peak_per_second_last_5m }} çağrı</span
                            >.
                        </p>
                    </div>

                    <dl class="grid grid-cols-2 gap-x-4 gap-y-1 text-sm sm:grid-cols-3">
                        <div class="flex justify-between gap-2 sm:block">
                            <dt class="hint">Toplam çağrı</dt>
                            <dd class="tabular-nums">{{ channel.calls.total }}</dd>
                        </div>
                        <div class="flex justify-between gap-2 sm:block">
                            <dt class="hint">429 (son 5 dk)</dt>
                            <dd class="tabular-nums" data-testid="rate-limited">
                                {{ channel.calls.rate_limited }} ({{ channel.calls.rate_limited_last_5m }})
                            </dd>
                        </div>
                        <div class="flex justify-between gap-2 sm:block">
                            <dt class="hint">Yanıtsız çağrı</dt>
                            <dd class="tabular-nums">{{ channel.calls.no_answer }}</dd>
                        </div>
                        <div class="flex justify-between gap-2 sm:block">
                            <dt class="hint">Geçici hata</dt>
                            <dd class="tabular-nums">{{ channel.calls.temporary }}</dd>
                        </div>
                        <div class="flex justify-between gap-2 sm:block">
                            <dt class="hint">Kalıcı ret</dt>
                            <dd class="tabular-nums">{{ channel.calls.permanent }}</dd>
                        </div>
                        <div class="flex justify-between gap-2 sm:block">
                            <dt class="hint">Durum sorgusu / karşılaştırma</dt>
                            <dd class="tabular-nums">{{ channel.calls.lookups }} / {{ channel.calls.lists }}</dd>
                        </div>
                    </dl>
                </article>
            </section>

            <section class="grid gap-4 lg:grid-cols-2">
                <article data-testid="system-queue" :data-looping="metrics.queue.looping_jobs" class="card space-y-4">
                    <h2 class="card-title">Kuyruk</h2>
                    <dl class="grid grid-cols-2 gap-2 sm:grid-cols-3">
                        <div class="stat">
                            <dt>Sırası gelmiş iş</dt>
                            <dd>{{ metrics.queue.ready }}</dd>
                        </div>
                        <div class="stat">
                            <dt>Zamanı bekleyen</dt>
                            <dd>{{ metrics.queue.delayed }}</dd>
                        </div>
                        <div class="stat">
                            <dt>Çalışan</dt>
                            <dd>{{ metrics.queue.reserved }}</dd>
                        </div>
                        <div class="stat">
                            <dt>En eski bekleyen</dt>
                            <dd
                                :class="{
                                    'text-amber-700':
                                        (metrics.queue.oldest_ready_seconds ?? 0) > metrics.queue.stall_after_seconds,
                                }"
                            >
                                {{ seconds(metrics.queue.oldest_ready_seconds) }}
                            </dd>
                        </div>
                        <div class="stat">
                            <dt>Hata veren iş</dt>
                            <dd :class="{ 'text-amber-700': metrics.queue.erroring_jobs > 0 }">
                                {{ metrics.queue.erroring_jobs }}
                            </dd>
                        </div>
                        <div class="stat">
                            <dt>Başarısız iş</dt>
                            <dd>{{ metrics.queue.failed_jobs }}</dd>
                        </div>
                    </dl>
                    <div v-if="metrics.queue.erroring.length" class="space-y-2">
                        <h3 class="text-sm font-medium">Son çalıştırmaları hata veren işler</h3>
                        <ul class="divide-y divide-stone-200 rounded-lg border border-stone-200 text-sm">
                            <li
                                v-for="job in metrics.queue.erroring"
                                :key="job.job_uuid"
                                data-testid="erroring-job"
                                class="space-y-1 p-3"
                            >
                                <div class="flex flex-wrap items-center gap-2">
                                    <span class="font-medium">
                                        {{ job.job_name }}{{ job.message_id ? ` · mesaj #${job.message_id}` : '' }}
                                    </span>
                                    <span
                                        class="badge"
                                        :class="
                                            job.errors >= metrics.queue.looping_after_errors
                                                ? 'bg-red-100 text-red-900'
                                                : 'bg-amber-100 text-amber-900'
                                        "
                                    >
                                        art arda {{ job.errors }} hata
                                    </span>
                                    <span class="hint">son: {{ time(job.last_error_at) }}</span>
                                </div>
                                <p class="text-xs break-words text-stone-600">{{ job.last_error }}</p>
                            </li>
                        </ul>
                    </div>
                    <p v-else class="hint">Hata vererek kuyrukta dönen iş yok.</p>
                </article>

                <article
                    data-testid="system-overdue"
                    :data-overdue="metrics.delivery.overdue_open_messages"
                    class="card space-y-4"
                >
                    <h2 class="card-title">Gönderim</h2>
                    <dl class="grid grid-cols-3 gap-2">
                        <div class="stat">
                            <dt>Açık mesaj</dt>
                            <dd>{{ metrics.delivery.open_messages }}</dd>
                        </div>
                        <div class="stat">
                            <dt>Süresi geçmiş</dt>
                            <dd :class="{ 'text-red-700': metrics.delivery.overdue_open_messages > 0 }">
                                {{ metrics.delivery.overdue_open_messages }}
                            </dd>
                        </div>
                        <div class="stat">
                            <dt>Sonuç bilinmiyor</dt>
                            <dd :class="{ 'text-amber-700': metrics.delivery.unknown_messages > 0 }">
                                {{ metrics.delivery.unknown_messages }}
                            </dd>
                        </div>
                    </dl>
                    <p class="hint">
                        Onaydan sonra {{ metrics.delivery.deadline_minutes }} dakika içinde sonuçlanmayan mesaj "süresi
                        geçmiş" sayılır; işi çalışmıyor demektir. Sonucu bilinmeyen mesajlar provider'a ulaşmış
                        olabilir, ikinci kez gönderilmez.
                    </p>
                    <ul
                        v-if="metrics.delivery.overdue.length"
                        class="divide-y divide-stone-200 rounded-lg border border-stone-200 text-sm"
                    >
                        <li v-for="message in metrics.delivery.overdue" :key="message.id" class="space-y-1 p-3">
                            <div class="flex flex-wrap items-center gap-2">
                                <RouterLink
                                    :to="{ name: 'delivery', params: { id: message.campaign_id } }"
                                    class="link"
                                >
                                    Kampanya #{{ message.campaign_id }}
                                </RouterLink>
                                <span>{{ CHANNEL_TEXT[message.channel] }} · mesaj #{{ message.id }}</span>
                                <span class="badge bg-red-100 text-red-900">{{ message.open_minutes }} dk açık</span>
                                <span class="hint"
                                    >{{ STATUS_TEXT[message.status] }}, {{ message.attempts }} deneme</span
                                >
                            </div>
                            <p v-if="message.last_error" class="text-xs text-stone-600">{{ message.last_error }}</p>
                        </li>
                    </ul>
                </article>
            </section>

            <article
                data-testid="system-reconciliation"
                :data-mismatches="metrics.reconciliation.mismatches"
                class="card space-y-4"
            >
                <div class="flex flex-wrap items-baseline justify-between gap-2">
                    <h2 class="card-title">Provider kayıtlarıyla karşılaştırma</h2>
                    <span v-if="metrics.reconciliation.last_checked_at" class="hint">
                        son karşılaştırma {{ dateTime(metrics.reconciliation.last_checked_at) }}
                    </span>
                </div>
                <dl class="grid grid-cols-2 gap-2 sm:grid-cols-4">
                    <div class="stat">
                        <dt>Biten kampanya</dt>
                        <dd>{{ metrics.reconciliation.finished_campaigns }}</dd>
                    </div>
                    <div class="stat">
                        <dt>Karşılaştırılan</dt>
                        <dd>{{ metrics.reconciliation.checked_campaigns }}</dd>
                    </div>
                    <div class="stat">
                        <dt>Uyuşmazlık</dt>
                        <dd :class="{ 'text-red-700': metrics.reconciliation.mismatches > 0 }">
                            {{ metrics.reconciliation.mismatches }}
                        </dd>
                    </div>
                    <div class="stat">
                        <dt>Yapılamayan kontrol</dt>
                        <dd :class="{ 'text-amber-700': metrics.reconciliation.failed_checks > 0 }">
                            {{ metrics.reconciliation.failed_checks }}
                        </dd>
                    </div>
                </dl>
                <p class="hint">
                    Gönderimi biten her kampanyanın mesajları, provider'ın kabul ettiği mesajların listesiyle
                    karşılaştırılır. Fark yalnızca gösterilir; yerel kayıt değiştirilmez.
                    <template v-if="metrics.reconciliation.unchecked_campaigns > 0">
                        {{ metrics.reconciliation.unchecked_campaigns }} kampanya henüz karşılaştırılmadı; sıradaki
                        yenilemelerde karşılaştırılır.
                    </template>
                </p>
                <ul
                    v-if="metrics.reconciliation.issues.length"
                    class="divide-y divide-stone-200 rounded-lg border border-red-200 text-sm"
                >
                    <li
                        v-for="issue in metrics.reconciliation.issues"
                        :key="`${issue.campaign_id}-${issue.channel}-${issue.message_id}-${issue.provider_message_id}`"
                        data-testid="reconciliation-issue"
                        class="flex flex-wrap items-center gap-2 p-3"
                    >
                        <RouterLink
                            v-if="issue.campaign_id"
                            :to="{ name: 'delivery', params: { id: issue.campaign_id } }"
                            class="link"
                        >
                            Kampanya #{{ issue.campaign_id }}
                        </RouterLink>
                        <span>{{ CHANNEL_TEXT[issue.channel] }}</span>
                        <span v-if="issue.recipient_name" class="text-stone-600">{{ issue.recipient_name }}</span>
                        <span class="badge bg-red-100 text-red-900">{{ ISSUE_TEXT[issue.type] }}</span>
                    </li>
                </ul>
            </article>
        </template>
    </main>
</template>
