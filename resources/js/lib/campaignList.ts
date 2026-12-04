import type { LocationQuery } from 'vue-router';
import type { Campaign, CampaignListMeta } from '@/types/campaign';

export type ListStatus = Campaign['status'] | null;

export interface ListQuery {
    page: number;
    status: ListStatus;
}

const STATUSES: readonly string[] = ['draft', 'approved'];

/**
 * The page and filter of the campaigns screen, read from its URL (`/campaigns?page=2&status=draft`). Anything else in
 * the URL (a typo, an old link) means the first page of every campaign, rather than an error.
 */
export function listQuery(query: LocationQuery): ListQuery {
    const page = typeof query.page === 'string' && /^[1-9][0-9]{0,5}$/u.test(query.page) ? Number(query.page) : 1;
    const status = typeof query.status === 'string' && STATUSES.includes(query.status) ? query.status : null;
    return { page, status: status as ListStatus };
}

/** The URL query for a page and filter; the first page and "all" are left out, so the plain address is the default. */
export function toQuery(query: ListQuery): Record<string, string> {
    return {
        ...(query.status === null ? {} : { status: query.status }),
        ...(query.page === 1 ? {} : { page: String(query.page) }),
    };
}

/** "21–40 / 45": which campaigns of the filter this page shows; "0 / 45" past the last page. */
export function rangeText(meta: CampaignListMeta, shown: number): string {
    if (shown === 0) {
        return `0 / ${meta.total}`;
    }
    const first = (meta.page - 1) * meta.per_page + 1;
    return `${first}–${first + shown - 1} / ${meta.total}`;
}
