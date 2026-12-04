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

export type ServerBlocker = 'already_approved' | 'invalid_draft' | 'no_reachable_recipients';

export interface Campaign {
    id: number;
    brief: string;
    status: 'draft' | 'approved';
    revision: Texts & { number: number; source: 'generated' | 'edited'; created_at: string };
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
    approval: { allowed: boolean; blockers: ServerBlocker[] };
    samples: Member[];
    created_at: string;
    updated_at: string;
}

export interface CampaignSummary {
    id: number;
    brief: string;
    status: Campaign['status'];
    current_revision: number;
    approved_revision: number | null;
    created_at: string;
    updated_at: string;
}

export interface Preview {
    audience_version: string;
    checks: DraftChecks;
    recipient: Member | null;
    rendered: {
        sms: { text: string; length: number; limit: number };
        email: { subject: string; subject_length: number; subject_limit: number; body: string };
    } | null;
}
