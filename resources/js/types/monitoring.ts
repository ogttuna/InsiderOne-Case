// Shapes of GET /api/metrics and GET /api/health (DECISIONS.md §21).
import type { MessageStatus, ReconciliationIssue } from '@/types/delivery';

export interface ChannelMetrics {
    messages: Record<MessageStatus | 'total' | 'open', number>;
    attempts: number;
    retried_messages: number;
    calls: {
        total: number;
        sends: number;
        lookups: number;
        lists: number;
        accepted: number;
        rate_limited: number;
        temporary: number;
        permanent: number;
        no_answer: number;
        last_minute: number;
        per_second_last_10s: number;
        peak_per_second_last_5m: number;
        rate_limited_last_5m: number;
    };
    rate_limit: { per_second: number; paused_until: string | null };
}

export interface ErroringJob {
    job_uuid: string;
    job_name: string;
    message_id: number | null;
    errors: number;
    last_error: string;
    first_error_at: string;
    last_error_at: string;
}

export interface OverdueMessage {
    id: number;
    campaign_id: number;
    channel: 'sms' | 'email';
    status: MessageStatus;
    attempts: number;
    last_error: string | null;
    open_minutes: number;
}

export interface Metrics {
    generated_at: string;
    channels: { sms: ChannelMetrics; email: ChannelMetrics };
    queue: {
        jobs: number;
        ready: number;
        delayed: number;
        reserved: number;
        stale_reserved: number;
        oldest_ready_seconds: number | null;
        stall_after_seconds: number;
        failed_jobs: number;
        erroring_jobs: number;
        looping_jobs: number;
        looping_after_errors: number;
        erroring: ErroringJob[];
    };
    delivery: {
        open_messages: number;
        unknown_messages: number;
        overdue_open_messages: number;
        deadline_minutes: number;
        overdue: OverdueMessage[];
    };
    reconciliation: {
        finished_campaigns: number;
        checked_campaigns: number;
        unchecked_campaigns: number;
        failed_checks: number;
        mismatches: number;
        campaigns_with_mismatches: number;
        last_checked_at: string | null;
        issues: ReconciliationIssue[];
    };
}

export type CheckStatus = 'ok' | 'warn' | 'fail' | 'unknown';

export interface Health {
    status: 'ok' | 'degraded' | 'unhealthy';
    checked_at: string;
    checks: Record<'database' | 'queue' | 'delivery', { status: CheckStatus; message?: string; problems?: string[] }>;
}
