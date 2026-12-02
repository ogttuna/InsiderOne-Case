import type { Delivery, DeliveryState, MessageStatus } from '@/types/delivery';

export const STATUS_TEXT: Record<MessageStatus, string> = {
    queued: 'Sırada',
    sending: 'Gönderiliyor',
    retrying: 'Yeniden denenecek',
    sent: 'Gönderildi',
    failed: 'Başarısız',
    skipped: 'Atlandı',
    unknown: 'Sonuç bilinmiyor',
};

export const SKIP_TEXT: Record<string, string> = {
    consent_withdrawn: 'kanal izni geri alındı',
    address_missing: 'adres artık yok',
    address_changed: 'adres onaydan sonra değişti',
    recipient_deleted: 'alıcı silindi',
};

/** Only a campaign that is still sending changes; the dashboard stops polling in every other state. */
export function isSettled(state: DeliveryState): boolean {
    return state !== 'sending';
}

/**
 * How far a delivery is: messages only ever move towards a final state, so a report with fewer finished messages
 * than the one shown is a late answer (see responseOrder).
 */
export function deliveryProgress(delivery: Delivery): number[] {
    return [isSettled(delivery.state) ? 1 : 0, delivery.total - delivery.pending];
}
