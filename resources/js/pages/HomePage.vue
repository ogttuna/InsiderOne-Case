<script setup lang="ts">
import { onMounted } from 'vue';
import { RouterLink } from 'vue-router';
import CampaignComposer from '@/components/CampaignComposer.vue';
import CampaignList from '@/components/CampaignList.vue';
import StateMessage from '@/components/StateMessage.vue';
import { useCampaignList } from '@/composables/useCampaignList';

const { campaigns, meta, loading, loadError, load } = useCampaignList();

onMounted(() => void load());
</script>

<template>
    <main class="mx-auto grid max-w-6xl gap-8 px-4 py-6 sm:px-6 sm:py-8 lg:px-8 xl:grid-cols-[minmax(0,1fr)_19rem]">
        <CampaignComposer />

        <aside class="space-y-3 xl:sticky xl:top-8 xl:self-start" aria-labelledby="recent-title">
            <div class="flex items-baseline justify-between gap-2">
                <h2 id="recent-title" class="card-title">Son kampanyalar</h2>
                <RouterLink v-if="campaigns.length" to="/campaigns" class="link text-xs"
                    >Tümünü gör ({{ meta?.counts.all ?? campaigns.length }})</RouterLink
                >
            </div>
            <StateMessage v-if="loading" kind="loading" title="Kampanyalar yükleniyor…" />
            <StateMessage
                v-else-if="loadError"
                kind="error"
                title="Kampanyalar yüklenemedi."
                :detail="loadError"
                retry-label="Yeniden dene"
                @retry="load"
            />
            <StateMessage
                v-else-if="campaigns.length === 0"
                kind="empty"
                title="Henüz kampanya yok."
                detail="Bir brief yazıp üretin; taslak kaydedilince burada görünür."
            />
            <CampaignList v-else data-testid="recent-campaigns" :campaigns="campaigns.slice(0, 8)" compact />
        </aside>
    </main>
</template>
