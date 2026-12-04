import { describe, expect, it } from 'vitest';
import { listQuery, rangeText, toQuery } from '@/lib/campaignList';
import type { CampaignListMeta } from '@/types/campaign';

const meta = (page: number, total: number): CampaignListMeta => ({
    page,
    per_page: 20,
    pages: Math.max(1, Math.ceil(total / 20)),
    total,
    status: null,
    counts: { all: total, draft: total, approved: 0 },
});

describe('the campaign list', () => {
    it('reads its page and filter from the URL, and anything else as the first page of every campaign', () => {
        expect(listQuery({ page: '2', status: 'draft' })).toEqual({ page: 2, status: 'draft' });
        expect(listQuery({})).toEqual({ page: 1, status: null });
        for (const page of ['0', '-1', 'iki', '1.5', '02', '9999999']) {
            expect(listQuery({ page, status: 'sent' })).toEqual({ page: 1, status: null });
        }
        expect(listQuery({ page: ['2', '3'] })).toEqual({ page: 1, status: null });
    });

    it('writes the first page and every campaign as the plain address', () => {
        expect(toQuery({ page: 1, status: null })).toEqual({});
        expect(toQuery({ page: 3, status: 'approved' })).toEqual({ page: '3', status: 'approved' });
        expect(listQuery(toQuery({ page: 3, status: 'approved' }))).toEqual({ page: 3, status: 'approved' });
    });

    it('says which campaigns of the filter a page shows', () => {
        expect(rangeText(meta(1, 21), 20)).toBe('1–20 / 21');
        expect(rangeText(meta(2, 21), 1)).toBe('21–21 / 21');
        expect(rangeText(meta(4, 45), 0)).toBe('0 / 45');
    });
});
