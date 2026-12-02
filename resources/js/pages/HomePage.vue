<script setup lang="ts">
import { onMounted, ref } from 'vue';
import { RouterLink } from 'vue-router';
import CampaignComposer from '@/components/CampaignComposer.vue';
import { api } from '@/lib/api';
import type { CampaignSummary } from '@/types/campaign';

const campaigns = ref<CampaignSummary[]>([]);

onMounted(async () => {
    const result = await api<CampaignSummary[]>('GET', '/api/campaigns');
    if (result.ok) {
        campaigns.value = result.data;
    }
});
</script>

<template>
    <CampaignComposer />
    <section v-if="campaigns.length" data-testid="recent-campaigns" class="bg-stone-50 px-4 pb-10 text-stone-900">
        <div class="mx-auto max-w-3xl space-y-2">
            <h2 class="font-medium">Son kampanyalar</h2>
            <ul class="divide-y divide-stone-200 rounded-md border border-stone-200 bg-white text-sm">
                <li v-for="item in campaigns" :key="item.id">
                    <RouterLink :to="`/campaigns/${item.id}`" class="flex gap-3 p-3 hover:bg-stone-50">
                        <span class="font-medium">#{{ item.id }}</span>
                        <span :class="item.status === 'approved' ? 'text-green-800' : 'text-stone-500'">
                            {{
                                item.status === 'approved'
                                    ? `Onaylandı (rev. ${item.approved_revision})`
                                    : `Taslak (rev. ${item.current_revision})`
                            }}
                        </span>
                        <span class="truncate text-stone-700">{{ item.brief }}</span>
                    </RouterLink>
                </li>
            </ul>
        </div>
    </section>
</template>
