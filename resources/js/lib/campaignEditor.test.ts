import { describe, expect, it } from 'vitest';
import {
    adopt,
    approvalBlockers,
    approvalOutcome,
    audienceChanged,
    changedSinceBase,
    hasConflict,
    copyTexts,
    copyRule,
    sameRule,
    isDirty,
    isLanguageDirty,
    isVariantDirty,
    receive,
    reviewAudience,
    savedMessage,
    type EditorState,
} from '@/lib/campaignEditor';
import type { Campaign, Texts } from '@/types/campaign';

const texts = (sms: string, en = 'Hi'): Texts => ({
    sms: { text: sms },
    email: { subject: 'Konu', body: 'Gövde' },
    en: { sms: { text: en }, email: { subject: 'Subject', body: 'Body' } },
});
const lengths = {
    sms: { limit: 160, longest: 0, over: 0, recipients: 2 },
    email_subject: { limit: 80, longest: 0, over: 0, recipients: 2 },
};
const checks = { lengths, missing_values: [], sms_segments: { max: 1, multipart: 0 } };

function campaign(revision: number, sms: string, overrides: Partial<Campaign> = {}): Campaign {
    return {
        id: 1,
        brief: 'Brief',
        status: 'draft',
        ab_test: false,
        revision: {
            rule: { conditions: [{ type: 'city', equals: 'İstanbul' }] },
            number: revision,
            source: 'edited',
            created_at: '',
            ...texts(sms),
            b: null,
        },
        approved_revision: null,
        approved_at: null,
        scheduled_for: null,
        schedule_cancelled_at: null,
        approved_audience: null,
        audience: {
            rule: { conditions: [{ type: 'city', equals: 'İstanbul' }] },
            summary: [],
            version: 'kitle-1',
            counts: { matching: 4, reachable: 3, sms: 2, email: 2, reference_date: '' },
            languages: { tr: 3, en: 0, fallback: 0 },
            changes: null,
        },
        checks: { problems: [], ...checks, en: checks },
        checks_b: null,
        split: null,
        approval: { allowed: true, blockers: [] },
        samples: [],
        created_at: '',
        updated_at: '',
        ...overrides,
    };
}

function editing(state: EditorState, sms: string): EditorState {
    return { ...state, texts: texts(sms) };
}

describe('the campaign editor', () => {
    it('keeps a rule-only edit unsaved and preserves it when another tab changes the rule', () => {
        const first = campaign(1, 'Bir');
        const state = adopt(null, first);
        state.rule.conditions[0] = { type: 'city', equals: 'Ankara' };
        expect(isDirty(state)).toBe(true);
        expect(first.revision.rule.conditions[0]).toEqual({ type: 'city', equals: 'İstanbul' });
        expect(approvalBlockers(state, first, false)).toEqual(['unsaved_changes']);
        const latest = campaign(2, 'Bir');
        latest.revision.rule = { conditions: [{ type: 'city', equals: 'İzmir' }] };
        const received = receive(state, latest);
        expect(received.rule.conditions[0]).toEqual({ type: 'city', equals: 'Ankara' });
        expect(approvalBlockers(received, latest, false)).toEqual(['conflict', 'unsaved_changes']);
        expect(adopt(received, latest).rule).toEqual(latest.revision.rule);
    });

    it('compares rule values regardless of object key order, without changing the saved rule while editing', () => {
        const rule = {
            conditions: [{ type: 'activity' as const, event: 'purchase' as const, happened: false, within_days: 30 }],
        };
        expect(
            sameRule(rule, { conditions: [{ within_days: 30, happened: false, event: 'purchase', type: 'activity' }] }),
        ).toBe(true);
        const copy = copyRule(rule);
        copy.conditions[0] = { type: 'activity', event: 'purchase', happened: false, within_days: 29 };
        expect(sameRule(copy, rule)).toBe(false);
        expect(rule.conditions[0]?.within_days).toBe(30);
    });

    it('follows newer revisions while nothing is edited', () => {
        const state = receive(receive(null, campaign(1, 'Bir')), campaign(2, 'İki'));

        expect([state.baseRevision, state.texts.sms.text, isDirty(state)]).toEqual([2, 'İki', false]);
    });

    it('keeps unsaved texts on their base when another tab saves a newer revision, and shows it as a conflict', () => {
        const mine = editing(receive(null, campaign(1, 'Bir')), 'Benim metnim');
        const latest = campaign(2, 'Öteki sekme');

        const state = receive(mine, latest);

        expect([state.baseRevision, state.texts.sms.text]).toEqual([1, 'Benim metnim']);
        expect(hasConflict(state, latest)).toBe(true);
        expect(approvalBlockers(state, latest, false)).toEqual(['conflict', 'unsaved_changes']);
    });

    it('moves to an approved campaign even with unsaved texts, which can no longer be saved', () => {
        const mine = editing(receive(null, campaign(1, 'Bir')), 'Benim metnim');
        const latest = campaign(1, 'Bir', {
            status: 'approved',
            approved_revision: 1,
            approval: { allowed: false, blockers: ['already_approved'] },
        });

        const state = receive(mine, latest);

        expect([state.texts.sms.text, isDirty(state)]).toEqual(['Bir', false]);
        expect(approvalBlockers(state, latest, false)).toEqual(['already_approved']);
    });

    it('counts a text typed back to its saved form, or written in another Unicode form, as unchanged', () => {
        const state = receive(null, campaign(1, 'şimdi'));

        expect(isDirty(editing(state, 'şimdi!'))).toBe(true);
        expect(isDirty(editing(state, 'şimdi'))).toBe(false);
    });

    it('blocks approval when the audience changed since it was reviewed, until the new one is reviewed', () => {
        const first = campaign(1, 'Bir');
        const state = receive(null, first);
        // Same counts, different people: only the version tells.
        const changed = campaign(1, 'Bir', { audience: { ...first.audience, version: 'kitle-2' } });

        const after = receive(state, changed);

        expect(after.reviewedAudience).toBe('kitle-1');
        expect(approvalBlockers(after, changed, false)).toEqual(['audience_changed']);

        const reviewed = reviewAudience(after, changed);
        expect(reviewed.reviewedAudience).toBe('kitle-2');
        expect(approvalBlockers(reviewed, changed, false)).toEqual([]);
    });

    it('never marks an audience as reviewed by itself: not when saving, discarding or following a new revision', () => {
        const state = receive(null, campaign(1, 'Bir'));
        const later = campaign(2, 'İki', {
            audience: { ...campaign(2, 'İki').audience, version: 'kitle-2' },
        });

        expect(adopt(state, later).reviewedAudience).toBe('kitle-1');
        expect(receive(state, later).reviewedAudience).toBe('kitle-1');
        expect(audienceChanged(receive(state, later), later)).toBe(true);
        // Once approved there is nothing left to review.
        expect(audienceChanged(state, { ...later, status: 'approved' })).toBe(false);
    });

    it('allows approval only for the saved latest revision with nothing in progress', () => {
        const latest = campaign(1, 'Bir');
        const state = receive(null, latest);

        expect(approvalBlockers(state, latest, false)).toEqual([]);
        expect(approvalBlockers(state, latest, true)).toEqual(['busy']);
        expect(approvalBlockers(editing(state, 'Değişti'), latest, false)).toEqual(['unsaved_changes']);

        const unreachable = campaign(1, 'Bir', {
            approval: { allowed: false, blockers: ['invalid_draft', 'no_reachable_recipients'] },
        });
        expect(approvalBlockers(state, unreachable, false)).toEqual(['invalid_draft', 'no_reachable_recipients']);
    });
});

describe('approvalOutcome', () => {
    it('tells an approval whose answer was lost only when the campaign shows it', () => {
        // Approved with this revision: it went through.
        expect(approvalOutcome(campaign(2, 'A', { status: 'approved', approved_revision: 2 }), 2)).toBe('approved');
        // Approved with another one, or a newer revision saved: it did not, and never will.
        expect(approvalOutcome(campaign(3, 'A', { status: 'approved', approved_revision: 3 }), 2)).toBe(
            'approved_other',
        );
        expect(approvalOutcome(campaign(3, 'A'), 2)).toBe('not_approved');
        // Still a draft at this revision: it may still be on its way, so nothing is known.
        expect(approvalOutcome(campaign(2, 'A'), 2)).toBe('unknown');
    });

    it('keeps variant B of an A/B campaign like variant A: unsaved edits in either variant are unsaved changes', () => {
        const ab = (revision: number, smsB: string): Campaign =>
            campaign(revision, 'A metni', {
                ab_test: true,
                revision: {
                    rule: { conditions: [{ type: 'city', equals: 'İstanbul' }] },
                    number: revision,
                    source: 'edited',
                    created_at: '',
                    ...texts('A metni'),
                    b: texts(smsB),
                },
            });
        const state = receive(null, ab(1, 'B metni'));
        expect([state.textsB?.sms.text, isDirty(state)]).toEqual(['B metni', false]);

        // An edit of B only: the campaign has unsaved changes, in variant B and not in A.
        const edited: EditorState = { ...state, textsB: texts('B yeni') };
        expect([isDirty(edited), isVariantDirty(edited, 'a'), isVariantDirty(edited, 'b')]).toEqual([
            true,
            false,
            true,
        ]);
        expect(approvalBlockers(edited, ab(1, 'B metni'), false)).toContain('unsaved_changes');

        // Unsaved B texts stay on their base when a newer revision arrives, and show as a conflict.
        const later = receive(edited, ab(2, 'Başka B'));
        expect([later.textsB?.sms.text, hasConflict(later, ab(2, 'Başka B'))]).toEqual(['B yeni', true]);

        // Saved: both variants move to the saved revision.
        const saved = adopt(edited, ab(2, 'B yeni'));
        expect([saved.baseTextsB?.sms.text, isDirty(saved)]).toEqual(['B yeni', false]);
    });

    it('has no variant B for a campaign with one content', () => {
        const state = receive(null, campaign(1, 'Tek'));
        expect([state.textsB, state.baseTextsB, isVariantDirty(state, 'b')]).toEqual([null, null, false]);
    });

    it('counts an edit of the English texts as unsaved, in that language only (DECISIONS.md §26)', () => {
        const saved = receive(null, campaign(1, 'Bir'));
        const state: EditorState = { ...saved, texts: texts('Bir', 'Hello there') };

        expect(isDirty(state)).toBe(true);
        expect([
            isLanguageDirty(state.texts, state.baseTexts, 'tr'),
            isLanguageDirty(state.texts, state.baseTexts, 'en'),
        ]).toEqual([false, true]);
        expect(approvalBlockers(state, campaign(1, 'Bir'), false)).toEqual(['unsaved_changes']);
    });

    it('copies both languages, so editing the copy leaves the saved English texts alone', () => {
        const saved = texts('Bir', 'One');
        const copy = copyTexts(saved);
        copy.en.sms.text = 'Changed';

        expect([saved.en.sms.text, copy.sms.text]).toEqual(['One', 'Bir']);
        expect(adopt(null, campaign(1, 'Bir')).texts.en).toEqual(texts('Bir').en);
    });
});

describe('a conflict is compared where the marketer is editing', () => {
    const ab = (number: number, aEn: string, bEn: string): Campaign => {
        const base = campaign(number, 'A Türkçe', { ab_test: true });
        return { ...base, revision: { ...base.revision, ...texts('A Türkçe', aEn), b: texts('B Türkçe', bEn) } };
    };

    it('shows the saved texts of the variant and language on screen, not variant A in Turkish', () => {
        const latest = ab(2, 'A English', 'B English, saved elsewhere');

        expect(savedMessage(latest, 'b', 'en')?.sms.text).toBe('B English, saved elsewhere');
        expect(savedMessage(latest, 'b', 'tr')?.sms.text).toBe('B Türkçe');
        expect(savedMessage(latest, 'a', 'en')?.sms.text).toBe('A English');
        expect(savedMessage(latest, 'a', 'tr')?.sms.text).toBe('A Türkçe');
        expect(savedMessage(campaign(2, 'Tek'), 'b', 'en')).toBeNull();
    });

    it('names every variant, language and field the newer revision changed', () => {
        const state = adopt(null, ab(1, 'A English', 'B English'));
        const latest = ab(2, 'A English', 'B English, saved elsewhere');
        latest.revision = { ...latest.revision, email: { subject: 'Yeni konu', body: 'Gövde' } };

        expect(changedSinceBase(state, latest)).toEqual([
            { variant: 'a', language: 'tr', fields: ['subject'] },
            { variant: 'b', language: 'en', fields: ['sms'] },
        ]);
        expect(changedSinceBase(state, ab(1, 'A English', 'B English'))).toEqual([]);
    });
});
