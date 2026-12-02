<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted } from 'vue';
import { RouterLink } from 'vue-router';
import { POLL_MS, useDelivery } from '@/composables/useDelivery';
import { SKIP_TEXT, STATUS_TEXT } from '@/lib/delivery';
import type { ChannelCounts, DeliveryMessage, DeliveryState } from '@/types/delivery';

const props = defineProps<{ id: number }>();

const { delivery, loadError, pollError, updatedAt, polling, refresh, dispose } = useDelivery(props.id);

const STATE_TEXT: Record<DeliveryState, string> = {
    draft: 'Kampanya henüz onaylanmadı; gönderim onaydan sonra başlar.',
    not_sent: 'Bu kampanya gönderim adımı eklenmeden önce onaylandı. Otomatik gönderilmez.',
    sending: 'Gönderiliyor',
    done: 'Gönderim tamamlandı',
};

const CHANNELS = [
    { key: 'sms', label: 'SMS' },
    { key: 'email', label: 'E-posta' },
] as const;

const COLUMNS: { key: keyof ChannelCounts; label: string }[] = [
    { key: 'total', label: 'Toplam' },
    { key: 'sent', label: 'Gönderildi' },
    { key: 'pending', label: 'Bekliyor' },
    { key: 'skipped', label: 'Atlandı' },
    { key: 'failed', label: 'Başarısız' },
    { key: 'unknown', label: 'Sonuç bilinmiyor' },
    { key: 'retried', label: 'Yeniden denenen' },
];

const finished = computed(() => (delivery.value === null ? 0 : delivery.value.total - delivery.value.pending));
const percent = computed(() =>
    delivery.value === null || delivery.value.total === 0
        ? 0
        : Math.round((finished.value / delivery.value.total) * 100),
);
const unknown = computed(() =>
    delivery.value === null ? 0 : delivery.value.channels.sms.unknown + delivery.value.channels.email.unknown,
);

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

function time(value: string | Date): string {
    return new Date(value).toLocaleTimeString('tr-TR');
}

onMounted(() => void refresh());
onBeforeUnmount(dispose);
</script>

<template>
    <main class="min-h-screen bg-stone-50 px-4 py-8 text-stone-900">
        <div class="mx-auto max-w-5xl space-y-6">
            <nav class="flex gap-4 text-sm text-stone-600">
                <RouterLink to="/" class="underline">← Yeni kampanya</RouterLink>
                <RouterLink :to="{ name: 'campaign', params: { id } }" class="underline">Kampanya #{{ id }}</RouterLink>
                <button type="button" data-testid="refresh" class="ml-auto underline" @click="refresh">
                    Şimdi yenile
                </button>
            </nav>

            <p
                v-if="loadError"
                data-testid="load-error"
                class="rounded-md border border-red-200 bg-red-50 p-4 text-sm text-red-900"
            >
                {{ loadError }}
            </p>
            <p v-else-if="!delivery" class="text-sm text-stone-600">Yükleniyor…</p>

            <template v-if="delivery">
                <header class="space-y-1">
                    <h1 class="text-2xl font-semibold">Gönderim · Kampanya #{{ delivery.campaign.id }}</h1>
                    <p class="text-sm"><span class="mr-1 text-stone-500">Brief:</span>{{ delivery.campaign.brief }}</p>
                    <p v-if="delivery.campaign.approved_at" class="text-sm text-stone-600">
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
                    class="space-y-3 rounded-md border border-stone-200 bg-white p-4"
                >
                    <div class="flex flex-wrap items-baseline justify-between gap-2">
                        <h2 class="font-medium">{{ STATE_TEXT[delivery.state] }}</h2>
                        <p
                            data-testid="polling"
                            :data-active="polling ? 'true' : 'false'"
                            class="text-xs text-stone-500"
                        >
                            <template v-if="polling">Canlı izleniyor ({{ POLL_MS / 1000 }} sn'de bir).</template>
                            <template v-else>İzleme durdu: değişecek bir şey kalmadı.</template>
                            <template v-if="updatedAt"> Son güncelleme {{ time(updatedAt) }}.</template>
                        </p>
                    </div>

                    <template v-if="delivery.total > 0">
                        <div class="h-2 overflow-hidden rounded bg-stone-200">
                            <div class="h-full bg-green-700 transition-all" :style="{ width: `${percent}%` }"></div>
                        </div>
                        <p class="text-sm text-stone-700">
                            {{ delivery.total }} mesajın {{ finished }} tanesi sonuçlandı ({{ percent }}%).
                        </p>
                    </template>

                    <p
                        v-if="pollError"
                        data-testid="poll-error"
                        class="rounded-md border border-amber-300 bg-amber-50 p-2 text-sm text-amber-900"
                    >
                        Son durum alınamadı ({{ pollError }}); yeniden deneniyor. Gösterilen, bilinen son durum.
                    </p>
                    <p
                        v-if="unknown > 0"
                        data-testid="unknown-warning"
                        class="rounded-md border border-amber-300 bg-amber-50 p-2 text-sm text-amber-900"
                    >
                        {{ unknown }} mesajın sağlayıcıya ulaşıp ulaşmadığı öğrenilemedi. Bu mesajlar ulaşmış olabilir;
                        ikinci kez gönderme riski alınmadığı için "sonuç bilinmiyor" olarak bırakıldı.
                    </p>
                </section>

                <section v-if="delivery.total > 0" class="overflow-x-auto rounded-md border border-stone-200 bg-white">
                    <table class="w-full text-sm">
                        <thead class="bg-stone-100 text-left text-stone-600">
                            <tr>
                                <th class="p-2 font-medium">Kanal</th>
                                <th v-for="column in COLUMNS" :key="column.key" class="p-2 text-right font-medium">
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
                                <td class="p-2 font-medium">{{ channel.label }}</td>
                                <td
                                    v-for="column in COLUMNS"
                                    :key="column.key"
                                    :data-count="column.key"
                                    class="p-2 text-right tabular-nums"
                                >
                                    {{ delivery.channels[channel.key][column.key] }}
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </section>

                <section v-if="delivery.messages.length" class="space-y-2">
                    <h2 class="font-medium">Mesajlar</h2>
                    <p class="text-xs text-stone-500">
                        Sorunlu olanlar önce; en fazla {{ delivery.messages.length }} mesaj gösteriliyor.
                    </p>
                    <ul class="divide-y divide-stone-200 rounded-md border border-stone-200 bg-white text-sm">
                        <li
                            v-for="message in delivery.messages"
                            :key="message.id"
                            data-testid="message-row"
                            :data-channel="message.channel"
                            :data-status="message.status"
                            :data-address="message.address"
                            class="space-y-1 p-3"
                        >
                            <div class="flex flex-wrap items-baseline gap-x-3 gap-y-1">
                                <span class="font-medium">{{ message.recipient_name }}</span>
                                <span class="text-stone-500">
                                    {{ message.channel === 'sms' ? 'SMS' : 'E-posta' }} · {{ message.address }}
                                </span>
                                <span
                                    class="rounded px-1.5 py-0.5 text-xs font-medium"
                                    :class="{
                                        'bg-green-100 text-green-900': message.status === 'sent',
                                        'bg-red-100 text-red-900': message.status === 'failed',
                                        'bg-amber-100 text-amber-900':
                                            message.status === 'unknown' || message.status === 'retrying',
                                        'bg-stone-100 text-stone-700': ['queued', 'sending', 'skipped'].includes(
                                            message.status,
                                        ),
                                    }"
                                >
                                    {{ STATUS_TEXT[message.status] }}
                                </span>
                                <span class="text-xs text-stone-500">{{ message.attempts }} deneme</span>
                            </div>
                            <p v-if="detail(message)" class="text-xs text-stone-600">{{ detail(message) }}</p>
                            <p v-if="message.subject" data-testid="message-subject" class="font-medium">
                                {{ message.subject }}
                            </p>
                            <p data-testid="message-body" class="whitespace-pre-wrap text-stone-800">
                                {{ message.body }}
                            </p>
                        </li>
                    </ul>
                </section>
            </template>
        </div>
    </main>
</template>
