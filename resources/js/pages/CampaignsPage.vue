<script setup lang="ts">
import { computed, onMounted } from 'vue';
import { RouterLink, useRoute } from 'vue-router';
import AppIcon from '@/components/AppIcon.vue';
import CampaignList from '@/components/CampaignList.vue';
import StateMessage from '@/components/StateMessage.vue';
import { useCampaignList } from '@/composables/useCampaignList';
import { listQuery, rangeText, toQuery, type ListStatus } from '@/lib/campaignList';

// The page and the filter are in the URL (`?page=2&status=draft`), so a reload, a shared link and the back button
// show the same campaigns. The screen is keyed by its full URL (App.vue): another page or filter mounts it afresh.
const route = useRoute();
const query = listQuery(route.query);
const { campaigns, meta, loading, loadError, load } = useCampaignList();

const FILTERS: { key: ListStatus; count: 'all' | 'draft' | 'approved'; label: string }[] = [
    { key: null, count: 'all', label: 'Tümü' },
    { key: 'draft', count: 'draft', label: 'Taslak' },
    { key: 'approved', count: 'approved', label: 'Onaylandı' },
];

const to = (page: number, status: ListStatus = query.status) => ({
    name: 'campaigns',
    query: toQuery({ page, status }),
});
const pastTheEnd = computed(() => meta.value !== null && campaigns.value.length === 0 && meta.value.total > 0);

onMounted(() => void load(query));
</script>

<template>
    <main class="mx-auto max-w-5xl space-y-6 px-4 py-6 sm:px-6 sm:py-8 lg:px-8">
        <header class="flex flex-wrap items-end justify-between gap-4">
            <div class="space-y-1">
                <h1 class="page-title">Kampanyalar</h1>
                <p class="page-lead">Kaydedilen her kampanya, en yenisi önce; taslaklar düzenlenip onaylanabilir.</p>
            </div>
            <RouterLink to="/" class="btn btn-primary"><AppIcon name="compose" /> Yeni kampanya</RouterLink>
        </header>

        <nav v-if="meta && meta.counts.all > 0" class="tabs" aria-label="Kampanya filtresi">
            <RouterLink
                v-for="item in FILTERS"
                :key="item.count"
                :to="to(1, item.key)"
                class="tab"
                :data-testid="`filter-${item.count}`"
                :data-count="meta.counts[item.count]"
                :aria-current="query.status === item.key ? 'page' : undefined"
            >
                {{ item.label }}
                <span class="text-xs text-ink-muted tabular-nums">{{ meta.counts[item.count] }}</span>
            </RouterLink>
        </nav>

        <StateMessage v-if="loading" kind="loading" title="Kampanyalar yükleniyor…" />
        <StateMessage
            v-else-if="loadError"
            kind="error"
            title="Kampanyalar yüklenemedi."
            :detail="loadError"
            retry-label="Yeniden dene"
            @retry="load(query)"
        />
        <StateMessage
            v-else-if="meta && meta.counts.all === 0"
            kind="empty"
            title="Henüz kampanya yok."
            detail="Yeni kampanya ekranında bir brief yazıp üretin."
        />
        <p
            v-else-if="meta && meta.total === 0"
            class="hint rounded-xl border border-dashed border-line-strong p-6 text-center"
        >
            Bu filtrede kampanya yok.
        </p>
        <p
            v-else-if="meta && pastTheEnd"
            data-testid="past-last-page"
            class="hint rounded-xl border border-dashed border-line-strong p-6 text-center"
        >
            Bu sayfada kampanya yok; son sayfa {{ meta.pages }}.
            <RouterLink :to="to(meta.pages)" class="link">Son sayfaya git</RouterLink>
        </p>
        <template v-else-if="meta">
            <CampaignList data-testid="campaign-list" :campaigns="campaigns" />
            <nav
                data-testid="pager"
                :data-page="meta.page"
                :data-pages="meta.pages"
                class="flex flex-wrap items-center justify-between gap-3 text-sm"
                aria-label="Sayfalar"
            >
                <p data-testid="list-range" class="text-ink-soft tabular-nums">
                    {{ rangeText(meta, campaigns.length) }} kampanya
                </p>
                <div v-if="meta.pages > 1" class="flex items-center gap-2">
                    <RouterLink
                        v-if="meta.page > 1"
                        :to="to(meta.page - 1)"
                        data-testid="page-prev"
                        class="btn btn-secondary btn-small"
                        rel="prev"
                    >
                        <AppIcon name="back" /> Önceki
                    </RouterLink>
                    <span class="px-1 text-ink-soft tabular-nums">Sayfa {{ meta.page }} / {{ meta.pages }}</span>
                    <RouterLink
                        v-if="meta.page < meta.pages"
                        :to="to(meta.page + 1)"
                        data-testid="page-next"
                        class="btn btn-secondary btn-small"
                        rel="next"
                    >
                        Sonraki <AppIcon name="chevron" />
                    </RouterLink>
                </div>
            </nav>
        </template>
    </main>
</template>
