// Shapes of the campaign API (DECISIONS.md §16).

export interface Texts {
    sms: { text: string };
    email: { subject: string; body: string };
}

export interface AudienceCounts {
    matching: number;
    reachable: number;
    sms: number;
    email: number;
    reference_date: string;
}

export interface LengthCheck {
    limit: number;
    longest: number;
    over: number;
    recipients: number;
}

export interface MissingValue {
    channel: 'sms' | 'email';
    field: string;
    recipients: number;
}

export interface DraftChecks {
    problems: { field: string; message: string }[];
    lengths: { sms: LengthCheck; email_subject: LengthCheck };
    missing_values: MissingValue[];
}

export interface Member {
    id: number;
    first_name: string;
    last_name: string;
    city: string;
    phone: string | null;
    email: string | null;
    sms_reachable: boolean;
    email_reachable: boolean;
}

/** The member fields that change what is sent, where, or how a message reads. */
export type MemberField = 'sms_reachable' | 'email_reachable' | 'phone' | 'email' | 'first_name' | 'last_name' | 'city';

/** What changed between the audience state the screen reviewed (`since`) and the current one (`version`). */
export interface AudienceChanges {
    since: string;
    version: string;
    counts: { before: AudienceCounts; after: AudienceCounts };
    added: { total: number; members: Member[] };
    removed: { total: number; members: Member[] };
    changed: { total: number; members: { before: Member; after: Member; fields: MemberField[] }[] };
}

/** An A/B campaign's variants (DECISIONS.md §25). */
export type Variant = 'a' | 'b';

/** Per variant: how many people get it, and how many of them each channel reaches. */
export type VariantSplit = Record<Variant, { people: number; sms: number; email: number }>;

export type ServerBlocker = 'already_approved' | 'invalid_draft' | 'no_reachable_recipients';

export interface Campaign {
    id: number;
    brief: string;
    status: 'draft' | 'approved';
    /** Two contents, A and B: chosen at generation, never changed (DECISIONS.md §25). */
    ab_test: boolean;
    /** Variant A's texts at the top, variant B's under `b` (null with one content). */
    revision: Texts & { number: number; source: 'generated' | 'edited'; created_at: string; b: Texts | null };
    approved_revision: number | null;
    approved_at: string | null;
    /** The time delivery was scheduled for (UTC); null when it started at approval (DECISIONS.md §24). */
    scheduled_for: string | null;
    schedule_cancelled_at: string | null;
    approved_audience: { version: string; counts: AudienceCounts; recorded_at: string } | null;
    audience: {
        rule: unknown;
        summary: string[];
        version: string;
        counts: AudienceCounts;
        changes: AudienceChanges | null;
    };
    checks: DraftChecks;
    checks_b: DraftChecks | null;
    /** Who gets which variant: the current audience's split before approval, the stored one after. */
    split: VariantSplit | null;
    approval: { allowed: boolean; blockers: ServerBlocker[] };
    samples: Member[];
    created_at: string;
    updated_at: string;
}

export interface CampaignSummary {
    id: number;
    brief: string;
    status: Campaign['status'];
    ab_test: boolean;
    current_revision: number;
    approved_revision: number | null;
    created_at: string;
    updated_at: string;
}

/** GET /api/campaigns: one page, and counts over every campaign (not the page) for the filters. */
export interface CampaignListMeta {
    page: number;
    per_page: number;
    pages: number;
    total: number;
    status: Campaign['status'] | null;
    counts: Record<'all' | Campaign['status'], number>;
}

export interface Rendered {
    sms: { text: string; length: number; limit: number };
    email: { subject: string; subject_length: number; subject_limit: number; body: string };
}

export interface Preview {
    audience_version: string;
    checks: DraftChecks;
    recipient: Member | null;
    rendered: Rendered | null;
    /** A/B campaigns only. */
    checks_b?: DraftChecks;
    rendered_b?: Rendered | null;
    /** The variant the previewed person gets. */
    recipient_variant?: Variant | null;
}
