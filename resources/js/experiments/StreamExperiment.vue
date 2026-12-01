<script setup lang="ts">
import { type StreamStatus, useNdjsonStream } from '@/composables/useNdjsonStream';

// Stage 3 experiment page (docs/PLAN.md). The answer comes from the local fake Claude API through the official SDK.
const { text, status, error, chunks, firstChunkMs, totalMs, start, cancel } = useNdjsonStream();

const labels: Record<StreamStatus, string> = {
    idle: 'Hazır',
    streaming: 'Yanıt akıyor…',
    completed: 'Tamamlandı',
    failed: 'Hata',
    cancelled: 'İptal edildi',
};

function run(scenario: 'normal' | 'drop'): void {
    void start('/api/experiments/stream', { scenario });
}
</script>

<template>
    <main class="mx-auto max-w-2xl space-y-4 p-6 text-stone-900">
        <header class="space-y-1">
            <h1 class="text-xl font-semibold">Aşama 3 · Streaming deneyi</h1>
            <p class="text-sm text-stone-600">
                Yanıt, yerel sahte Claude servisinden resmî SDK üzerinden gelir. Gerçek API çağrılmaz.
            </p>
        </header>

        <div class="flex flex-wrap gap-2">
            <button
                type="button"
                data-testid="start-normal"
                class="rounded bg-stone-900 px-3 py-1.5 text-sm text-white disabled:opacity-40"
                :disabled="status === 'streaming'"
                @click="run('normal')"
            >
                Normal yanıt
            </button>
            <button
                type="button"
                data-testid="start-drop"
                class="rounded border border-stone-400 px-3 py-1.5 text-sm disabled:opacity-40"
                :disabled="status === 'streaming'"
                @click="run('drop')"
            >
                Bağlantı yarıda kopsun
            </button>
            <button
                type="button"
                data-testid="cancel"
                class="rounded border border-stone-400 px-3 py-1.5 text-sm disabled:opacity-40"
                :disabled="status !== 'streaming'"
                @click="cancel"
            >
                İptal et
            </button>
        </div>

        <p data-testid="stream-status" :data-status="status" class="text-sm" role="status">
            Durum: <strong>{{ labels[status] }}</strong>
            <span v-if="error" class="text-red-700"> — {{ error }}</span>
        </p>

        <pre
            data-testid="stream-output"
            class="min-h-24 rounded border border-stone-300 bg-white p-3 font-sans text-sm whitespace-pre-wrap"
            >{{ text }}</pre>

        <p class="text-xs text-stone-500">
            Parça: {{ chunks }} · İlk parça: {{ firstChunkMs ?? '—' }} ms · Toplam: {{ totalMs ?? '—' }} ms
        </p>
    </main>
</template>
