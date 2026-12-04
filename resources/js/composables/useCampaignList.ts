import { ref } from 'vue';
import { api } from '@/lib/api';
import type { ListQuery } from '@/lib/campaignList';
import type { CampaignListMeta, CampaignSummary } from '@/types/campaign';

/** One page of the saved campaigns (GET /api/campaigns), newest first, with the counts the filters show. */
export function useCampaignList() {
    const campaigns = ref<CampaignSummary[]>([]);
    const meta = ref<CampaignListMeta | null>(null);
    const loading = ref(true);
    const loadError = ref<string | null>(null);
    /** Only the latest request is shown: a retry may overtake an earlier one. */
    let latest = 0;

    async function load(query: ListQuery = { page: 1, status: null }): Promise<void> {
        const ticket = ++latest;
        loading.value = true;
        loadError.value = null;
        const params = new URLSearchParams({ page: String(query.page) });
        if (query.status !== null) {
            params.set('status', query.status);
        }
        const result = await api<CampaignSummary[]>('GET', `/api/campaigns?${params.toString()}`);
        if (ticket !== latest) {
            return;
        }
        loading.value = false;
        if (result.ok) {
            campaigns.value = result.data;
            meta.value = (result.meta as CampaignListMeta | undefined) ?? null;
        } else {
            loadError.value = result.error.message;
        }
    }

    return { campaigns, meta, loading, loadError, load };
}
