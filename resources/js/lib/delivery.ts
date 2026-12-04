import type { Delivery, DeliveryState, MessageStatus, ReconciliationIssueType } from '@/types/delivery';

export const CHANNEL_TEXT = { sms: 'SMS', email: 'E-posta' } as const;

export const STATUS_TEXT: Record<MessageStatus, string> = {
    queued: 'Sırada',
    sending: 'Gönderiliyor',
    retrying: 'Yeniden denenecek',
    sent: 'Gönderildi',
    failed: 'Başarısız',
    skipped: 'Atlandı',
    unknown: 'Sonuç bilinmiyor',
};

/** Badge colours per status: green for sent, red for failed, amber for what needs a look. */
export const STATUS_TONE: Record<MessageStatus, string> = {
    queued: 'bg-stone-100 text-stone-700',
    sending: 'bg-sky-100 text-sky-900',
    retrying: 'bg-amber-100 text-amber-900',
    sent: 'bg-emerald-100 text-emerald-900',
    failed: 'bg-red-100 text-red-900',
    skipped: 'bg-stone-200 text-stone-700',
    unknown: 'bg-amber-100 text-amber-900',
};

/** What a difference from the provider's records means (DECISIONS.md §21). */
export const ISSUE_TEXT: Record<ReconciliationIssueType, string> = {
    sent_not_found: 'Bizde gönderildi, provider kaydında yok',
    id_differs: 'Provider kaydındaki mesaj kimliği bizdekinden farklı',
    accepted_but_failed: 'Bizde başarısız, provider kabul etmiş',
    accepted_but_skipped: 'Bizde atlandı, provider kabul etmiş',
    unexpected: 'Provider kaydında bu kampanyanın bizde olmayan bir mesajı var',
    unknown_accepted: 'Sonucu bilinmiyordu; provider kabul etmiş görünüyor',
    unknown_not_found: 'Sonucu bilinmiyordu; provider kaydında yok',
};

export const SKIP_TEXT: Record<string, string> = {
    consent_withdrawn: 'kanal izni geri alındı',
    address_missing: 'adres artık yok',
    address_changed: 'adres onaydan sonra değişti',
    recipient_deleted: 'alıcı silindi',
    schedule_cancelled: 'planlanan gönderim iptal edildi',
};

/**
 * Only a campaign waiting for its scheduled time or still sending changes; the dashboard stops polling in every other
 * state.
 */
export function isSettled(state: DeliveryState): boolean {
    return state !== 'sending' && state !== 'scheduled';
}

/**
 * How far a delivery is: it waits for its time, then sends, then is settled, and messages only ever move towards a
 * final state. A report behind the one shown is a late answer (see responseOrder).
 */
export function deliveryProgress(delivery: Delivery): number[] {
    const stage = delivery.state === 'scheduled' ? 0 : delivery.state === 'sending' ? 1 : 2;
    return [stage, delivery.total - delivery.pending];
}
