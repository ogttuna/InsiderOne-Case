<script setup lang="ts">
import { onMounted, ref } from 'vue';
import { RouterLink } from 'vue-router';
import CampaignComposer from '@/components/CampaignComposer.vue';
import StateMessage from '@/components/StateMessage.vue';
import { api } from '@/lib/api';
import type { CampaignSummary } from '@/types/campaign';

const campaigns = ref<CampaignSummary[]>([]);
const loading = ref(true);
const loadError = ref<string | null>(null);

async function loadCampaigns(): Promise<void> {
    loading.value = true;
    loadError.value = null;
    const result = await api<CampaignSummary[]>('GET', '/api/campaigns');
    loading.value = false;
    if (result.ok) {
        campaigns.value = result.data;
    } else {
        loadError.value = result.error.message;
    }
}

function created(value: string): string {
    return new Date(value).toLocaleString('tr-TR', { dateStyle: 'short', timeStyle: 'short' });
}

onMounted(() => void loadCampaigns());
</script>

<template>
    <main class="mx-auto grid max-w-6xl gap-6 px-4 py-6 sm:py-8 lg:grid-cols-[minmax(0,1fr)_20rem]">
        <CampaignComposer />

        <aside
            data-testid="recent-campaigns"
            class="space-y-3 lg:sticky lg:top-20 lg:self-start"
            aria-label="Son kampanyalar"
        >
            <h2 class="text-sm font-semibold text-stone-700">Son kampanyalar</h2>
            <StateMessage v-if="loading" kind="loading" title="Kampanyalar yükleniyor…" />
            <StateMessage
                v-else-if="loadError"
                kind="error"
                title="Kampanyalar yüklenemedi."
                :detail="loadError"
                retry-label="Yeniden dene"
                @retry="loadCampaigns"
            />
            <StateMessage
                v-else-if="campaigns.length === 0"
                kind="empty"
                title="Henüz kampanya yok."
                detail="Bir brief yazıp üretin; taslak kaydedilince burada görünür."
            />
            <ul
                v-else
                class="max-h-[70vh] divide-y divide-stone-200 overflow-y-auto rounded-xl border border-stone-200 bg-white text-sm shadow-xs"
            >
                <li v-for="item in campaigns" :key="item.id">
                    <RouterLink
                        :to="`/campaigns/${item.id}`"
                        class="block space-y-1 p-3 hover:bg-stone-50 focus-visible:bg-stone-50 focus-visible:outline-none"
                    >
                        <span class="flex items-center gap-2">
                            <span class="font-semibold">#{{ item.id }}</span>
                            <span
                                class="badge"
                                :class="
                                    item.status === 'approved'
                                        ? 'bg-emerald-100 text-emerald-900'
                                        : 'bg-stone-100 text-stone-700'
                                "
                            >
                                {{
                                    item.status === 'approved'
                                        ? `Onaylandı (rev. ${item.approved_revision})`
                                        : `Taslak (rev. ${item.current_revision})`
                                }}
                            </span>
                            <span class="ml-auto text-xs text-stone-400">{{ created(item.created_at) }}</span>
                        </span>
                        <span class="line-clamp-2 text-stone-600">{{ item.brief }}</span>
                    </RouterLink>
                </li>
            </ul>
        </aside>
    </main>
</template>
