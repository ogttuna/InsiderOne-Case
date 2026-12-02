// Shapes of GET /api/campaigns/{id}/delivery (DECISIONS.md §17).

export type DeliveryState = 'draft' | 'not_sent' | 'sending' | 'done';

export type MessageStatus = 'queued' | 'sending' | 'retrying' | 'sent' | 'failed' | 'skipped' | 'unknown';

export type ChannelCounts = Record<MessageStatus | 'total' | 'pending' | 'attempts' | 'retried', number>;

export interface DeliveryMessage {
    id: number;
    channel: 'sms' | 'email';
    recipient_id: number;
    recipient_name: string;
    address: string;
    subject: string | null;
    body: string;
    status: MessageStatus;
    attempts: number;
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
        approved_revision: number | null;
        approved_at: string | null;
    };
    state: DeliveryState;
    total: number;
    pending: number;
    channels: { sms: ChannelCounts; email: ChannelCounts };
    finished_at: string | null;
    messages: DeliveryMessage[];
}
