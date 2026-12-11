import type { Language, Texts } from '@/types/campaign';

// Shapes of GET /api/campaigns/{id}/delivery (DECISIONS.md §17).

export type DeliveryState = 'draft' | 'not_sent' | 'scheduled' | 'cancelled' | 'sending' | 'done';

export type MessageStatus = 'queued' | 'sending' | 'retrying' | 'sent' | 'failed' | 'skipped' | 'unknown';

export type ChannelCounts = Record<
    MessageStatus | 'total' | 'pending' | 'attempts' | 'retried' | 'calls' | 'rate_limited',
    number
>;

/** One variant's delivery results in an A/B campaign (DECISIONS.md §25): no opens or clicks, only delivery. */
export type VariantCounts = Record<MessageStatus | 'people' | 'total' | 'pending', number> & {
    channels: {
        sms: Omit<ChannelCounts, 'calls' | 'rate_limited'>;
        email: Omit<ChannelCounts, 'calls' | 'rate_limited'>;
    };
    /** The approved texts: Turkish at the top, English under `en` (DECISIONS.md §26). */
    texts: Texts | null;
};

export interface DeliveryReason {
    channel: 'sms' | 'email';
    status: 'failed' | 'skipped' | 'unknown';
    skip_reason: string | null;
    reason: string | null;
    count: number;
}

export type ReconciliationIssueType =
    | 'sent_not_found'
    | 'id_differs'
    | 'accepted_but_failed'
    | 'accepted_but_skipped'
    | 'unexpected'
    | 'unknown_accepted'
    | 'unknown_not_found';

export interface ReconciliationIssue {
    type: ReconciliationIssueType;
    severity: 'mismatch' | 'info';
    channel: 'sms' | 'email';
    message_id: number | null;
    recipient_name: string | null;
    status: MessageStatus | null;
    provider_message_id: string | null;
    /** Present in the metrics' list, which spans campaigns. */
    campaign_id?: number;
}

/** The comparison with the provider's records (DECISIONS.md §21); counts are null when it could not be made. */
export interface Reconciliation {
    checked_at: string;
    provider_accepted: number | null;
    mismatches: number | null;
    issues: ReconciliationIssue[];
    error: string | null;
}

export interface DeliveryMessage {
    id: number;
    channel: 'sms' | 'email';
    variant: 'a' | 'b' | null;
    /** The language the message was written in; null for messages written before languages existed. */
    language: Language | null;
    recipient_id: number;
    recipient_name: string;
    address: string;
    subject: string | null;
    body: string;
    status: MessageStatus;
    attempts: number;
    rate_limited_attempts: number;
    counted_attempts: number;
    outcome_unknown: boolean;
    skip_reason: string | null;
    last_error: string | null;
    provider_message_id: string | null;
    next_attempt_at: string | null;
    updated_at: string;
}

export interface Delivery {
    campaign: {
        id: number;
        brief: string;
        status: 'draft' | 'approved';
        ab_test: boolean;
        approved_revision: number | null;
        approved_at: string | null;
        scheduled_for: string | null;
        schedule_cancelled_at: string | null;
    };
    state: DeliveryState;
    /** When delivery starts (the approval, or the scheduled time) and when its hour is over. */
    starts_at: string | null;
    deadline_at: string | null;
    total: number;
    pending: number;
    channels: { sms: ChannelCounts; email: ChannelCounts };
    variants: { a: VariantCounts; b: VariantCounts } | null;
    finished_at: string | null;
    reasons: DeliveryReason[];
    reconciliation: Reconciliation | null;
    messages: DeliveryMessage[];
}
