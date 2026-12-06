<script setup lang="ts">
import { RouterLink } from 'vue-router';
import AppIcon from '@/components/AppIcon.vue';
import type { CampaignSummary } from '@/types/campaign';

// The saved campaigns, newest first. Compact on the generation screen, with the brief on two lines elsewhere.
defineProps<{ campaigns: CampaignSummary[]; compact?: boolean }>();

function created(value: string): string {
    return new Date(value).toLocaleString('tr-TR', { dateStyle: 'short', timeStyle: 'short' });
}
</script>

<template>
    <ul class="divide-y divide-line overflow-hidden rounded-xl border border-line bg-white text-sm">
        <li v-for="item in campaigns" :key="item.id" :data-campaign-id="item.id">
            <RouterLink
                :to="`/campaigns/${item.id}`"
                class="group flex items-start gap-3 px-4 py-3 transition-colors hover:bg-paper focus-visible:bg-paper focus-visible:outline-none"
            >
                <span class="min-w-0 flex-1 space-y-1">
                    <span class="flex flex-wrap items-center gap-x-2 gap-y-1">
                        <span class="font-semibold tabular-nums">#{{ item.id }}</span>
                        <span
                            class="badge"
                            :class="
                                item.status === 'approved'
                                    ? 'bg-accent-soft text-accent-strong'
                                    : 'bg-paper text-ink-soft'
                            "
                        >
                            {{
                                item.status === 'approved'
                                    ? `Onaylandı (rev. ${item.approved_revision})`
                                    : `Taslak (rev. ${item.current_revision})`
                            }}
                        </span>
                        <span v-if="item.ab_test" class="badge bg-variant-a-soft text-variant-a">A/B</span>
                        <span v-if="!compact" class="ml-auto text-xs whitespace-nowrap text-ink-muted tabular-nums">{{
                            created(item.created_at)
                        }}</span>
                    </span>
                    <span class="text-ink-soft" :class="compact ? 'line-clamp-2' : 'line-clamp-2 sm:line-clamp-1'">
                        {{ item.brief }}
                    </span>
                    <span v-if="compact" class="block text-xs text-ink-muted tabular-nums">{{
                        created(item.created_at)
                    }}</span>
                </span>
                <AppIcon
                    name="chevron"
                    class="mt-0.5 text-ink-muted/60 transition-transform group-hover:translate-x-0.5 group-hover:text-ink"
                />
            </RouterLink>
        </li>
    </ul>
</template>
