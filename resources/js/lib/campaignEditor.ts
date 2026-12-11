import type { Campaign, Language, MessageTexts, SegmentRule, ServerBlocker, Texts, Variant } from '@/types/campaign';

/**
 * What the editor is working on: the revision it started from, the texts on screen and the audience state the
 * marketer has reviewed. Kept apart from the latest campaign the server reported, so that neither a newer revision
 * saved elsewhere nor a changed audience silently becomes what an approval is given for (DECISIONS.md §16).
 */
export interface EditorState {
    baseRevision: number;
    baseRule: SegmentRule;
    rule: SegmentRule;
    baseTexts: Texts;
    texts: Texts;
    /** Variant B of an A/B campaign (DECISIONS.md §25), kept like the texts above (variant A); null otherwise. */
    baseTextsB: Texts | null;
    textsB: Texts | null;
    reviewedAudience: string;
}

export type Blocker = ServerBlocker | 'audience_changed' | 'unsaved_changes' | 'conflict' | 'busy';

export const BLOCKER_TEXT: Record<Blocker, string> = {
    already_approved: 'Kampanya zaten onaylandı.',
    invalid_draft: 'Kaydedilmiş taslak kontrolden geçmiyor; hataları düzeltip kaydedin.',
    no_reachable_recipients: 'Kitlede SMS ya da e-postayla ulaşılabilen kimse yok.',
    audience_changed: 'Kitle, incelediğinizden bu yana değişti; değişiklikleri ve güncel kitleyi inceleyin.',
    unsaved_changes: 'Kaydedilmemiş değişiklikler var; onay yalnızca kaydedilmiş kural ve metinlere verilir.',
    conflict: 'Kampanya başka bir yerde güncellendi; önce güncel hali gözden geçirin.',
    busy: 'Bir işlem sürüyor.',
};

function copyMessage(texts: MessageTexts): MessageTexts {
    return { sms: { text: texts.sms.text }, email: { subject: texts.email.subject, body: texts.email.body } };
}

/** A copy of a content in both languages (DECISIONS.md §26). */
export function copyTexts(texts: Texts): Texts {
    return { ...copyMessage(texts), en: copyMessage(texts.en) };
}

function sameMessage(a: MessageTexts, b: MessageTexts): boolean {
    const norm = (value: string): string => value.normalize('NFC');
    return (
        norm(a.sms.text) === norm(b.sms.text) &&
        norm(a.email.subject) === norm(b.email.subject) &&
        norm(a.email.body) === norm(b.email.body)
    );
}

export function sameTexts(a: Texts, b: Texts): boolean {
    return sameMessage(a, b) && sameMessage(a.en, b.en);
}

/** Unsaved changes in one language of a content. */
export function isLanguageDirty(texts: Texts | null, base: Texts | null, language: Language): boolean {
    if (texts === null || base === null) {
        return texts !== base;
    }
    return language === 'en' ? !sameMessage(texts.en, base.en) : !sameMessage(texts, base);
}

function sameVariant(a: Texts | null, b: Texts | null): boolean {
    return a === null || b === null ? a === b : sameTexts(a, b);
}

/** Unsaved changes in either variant. */
export function isDirty(state: EditorState): boolean {
    return (
        !sameRule(state.rule, state.baseRule) ||
        !sameTexts(state.texts, state.baseTexts) ||
        !sameVariant(state.textsB, state.baseTextsB)
    );
}

export function copyRule(rule: SegmentRule): SegmentRule {
    return { conditions: rule.conditions.map((condition) => ({ ...condition })) };
}

export function sameRule(a: SegmentRule, b: SegmentRule): boolean {
    return (
        a.conditions.length === b.conditions.length &&
        a.conditions.every((condition, i) => {
            const other = b.conditions[i];
            if (condition.type === 'city') return other?.type === 'city' && condition.equals === other.equals;
            return (
                other?.type === 'activity' &&
                condition.event === other.event &&
                condition.happened === other.happened &&
                condition.within_days === other.within_days
            );
        })
    );
}

/** Unsaved changes in one variant. */
export function isVariantDirty(state: EditorState, variant: 'a' | 'b'): boolean {
    return variant === 'a' ? !sameTexts(state.texts, state.baseTexts) : !sameVariant(state.textsB, state.baseTextsB);
}

/**
 * Moves the editor to the latest saved revision, dropping unsaved texts. The reviewed audience stays: only the
 * marketer marks a new audience as reviewed. A first look at a campaign is the review of the audience it shows.
 */
export function adopt(state: EditorState | null, latest: Campaign): EditorState {
    return {
        baseRevision: latest.revision.number,
        baseRule: copyRule(latest.revision.rule),
        rule: copyRule(latest.revision.rule),
        baseTexts: copyTexts(latest.revision),
        texts: copyTexts(latest.revision),
        baseTextsB: latest.revision.b === null ? null : copyTexts(latest.revision.b),
        textsB: latest.revision.b === null ? null : copyTexts(latest.revision.b),
        reviewedAudience: state?.reviewedAudience ?? latest.audience.version,
    };
}

/**
 * Takes in the campaign as the server now reports it. Without unsaved changes the editor moves to the latest
 * revision; with unsaved changes it keeps them on their original base, and the newer revision shows as a conflict.
 * An approved campaign can no longer be edited, so the editor always moves to it.
 */
export function receive(state: EditorState | null, latest: Campaign): EditorState {
    if (state === null || !isDirty(state) || latest.status === 'approved') {
        return adopt(state, latest);
    }
    return state;
}

export function hasConflict(state: EditorState, latest: Campaign): boolean {
    return state.baseRevision !== latest.revision.number;
}

/** What the latest revision saved for one variant and language: what a conflict on that tab is compared with. */
export function savedMessage(latest: Campaign, variant: Variant, language: Language): MessageTexts | null {
    const content = variant === 'b' ? latest.revision.b : latest.revision;
    if (content === null) {
        return null;
    }
    return language === 'en' ? content.en : content;
}

export type MessageField = 'sms' | 'subject' | 'body';

/** Where the latest revision differs from the one the editor started from. */
export interface ChangedPart {
    variant: Variant;
    language: Language;
    fields: MessageField[];
}

function changedFields(base: MessageTexts, latest: MessageTexts): MessageField[] {
    const norm = (value: string): string => value.normalize('NFC');
    const fields: MessageField[] = [];
    if (norm(base.sms.text) !== norm(latest.sms.text)) fields.push('sms');
    if (norm(base.email.subject) !== norm(latest.email.subject)) fields.push('subject');
    if (norm(base.email.body) !== norm(latest.email.body)) fields.push('body');
    return fields;
}

/**
 * The variants, languages and fields the newer revision saved elsewhere changed, compared with the revision the
 * editor started from. Shown with a conflict, so the marketer knows where to look whatever tab is open.
 */
export function changedSinceBase(state: EditorState, latest: Campaign): ChangedPart[] {
    const parts: ChangedPart[] = [];
    const pairs: [Variant, Texts | null, Texts | null][] = [
        ['a', state.baseTexts, latest.revision],
        ['b', state.baseTextsB, latest.revision.b],
    ];
    for (const [variant, base, saved] of pairs) {
        if (base === null || saved === null) continue;
        for (const language of ['tr', 'en'] as const) {
            const fields = changedFields(language === 'en' ? base.en : base, language === 'en' ? saved.en : saved);
            if (fields.length > 0) parts.push({ variant, language, fields });
        }
    }
    return parts;
}

/** The audience is no longer the one the marketer reviewed (people, channels, addresses or message values). */
export function audienceChanged(state: EditorState, latest: Campaign): boolean {
    return latest.status === 'draft' && state.reviewedAudience !== latest.audience.version;
}

/** The marketer has reviewed the audience as the server last reported it; approvals now name that one. */
export function reviewAudience(state: EditorState, latest: Campaign): EditorState {
    return { ...state, reviewedAudience: latest.audience.version };
}

/**
 * Why the revision on screen cannot be approved right now; empty when it can. The server's reasons are about the
 * latest saved revision; the others are about the screen.
 */
/**
 * What the campaign as the server now has it says about an approval of `revision` whose answer was lost:
 * - `approved`: it went through;
 * - `approved_other`, `not_approved`: it did not and never will (an approved campaign is not approved again, and
 *   only the latest revision of a draft can be approved);
 * - `unknown`: still a draft at that revision. The approval may still be on its way or being processed.
 */
export type ApprovalOutcome = 'approved' | 'approved_other' | 'not_approved' | 'unknown';

export function approvalOutcome(latest: Campaign, revision: number): ApprovalOutcome {
    if (latest.status === 'approved') {
        return latest.approved_revision === revision ? 'approved' : 'approved_other';
    }
    return latest.revision.number === revision ? 'unknown' : 'not_approved';
}

export function approvalBlockers(state: EditorState, latest: Campaign, busy: boolean): Blocker[] {
    const blockers: Blocker[] = [...latest.approval.blockers];
    if (latest.status !== 'approved') {
        if (audienceChanged(state, latest)) {
            blockers.push('audience_changed');
        }
        if (hasConflict(state, latest)) {
            blockers.push('conflict');
        }
        if (isDirty(state)) {
            blockers.push('unsaved_changes');
        }
        if (busy) {
            blockers.push('busy');
        }
    }
    return blockers;
}
