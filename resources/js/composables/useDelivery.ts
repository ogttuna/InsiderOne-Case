import { computed, ref } from 'vue';
import { api } from '@/lib/api';
import { deliveryProgress, isSettled } from '@/lib/delivery';
import { nextPollDelay, withTimeLimit } from '@/lib/polling';
import { responseOrder } from '@/lib/responseOrder';
import type { Delivery } from '@/types/delivery';

export const POLL_MS = 1500;
/** A request still waiting after this long counts as failed: the screen says so instead of looking current. */
export const POLL_TIMEOUT_MS = 10_000;

/**
 * Follows a campaign's delivery (R-14): asks the server every 1.5 s and stops once nothing is left to change. The
 * state is computed by the server from the messages on every request, so reloading the page simply continues.
 *
 * A failed request, or one without an answer within POLL_TIMEOUT_MS, keeps the last known state on screen, says so
 * and asks again, waiting longer after each failure in a row (TK-7); the first answer after a failure brings the
 * screen up to date and the normal interval back.
 */
export function useDelivery(id: number) {
    const delivery = ref<Delivery | null>(null);
    const loadError = ref<string | null>(null);
    const pollError = ref<string | null>(null);
    const updatedAt = ref<Date | null>(null);
    const polling = ref(false);
    const failures = ref(0);
    const cancelling = ref(false);
    const cancelNotice = ref<{ kind: 'error' | 'info'; message: string } | null>(null);

    // A late answer never takes the dashboard back to fewer finished messages.
    const order = responseOrder<Delivery>(deliveryProgress);
    let timer: ReturnType<typeof setTimeout> | undefined;
    let current: AbortController | undefined;
    let disposed = false;

    const settled = computed(() => delivery.value !== null && isSettled(delivery.value.state));

    async function refresh(): Promise<void> {
        clearTimeout(timer);
        // A manual refresh replaces a request still waiting.
        current?.abort();
        const own = new AbortController();
        current = own;
        const ticket = order.issue();
        const timed = await withTimeLimit(
            (signal) => api<Delivery>('GET', `/api/campaigns/${id}/delivery`, undefined, signal),
            POLL_TIMEOUT_MS,
            own.signal,
        );
        if (disposed || current !== own || (!timed.done && timed.reason === 'cancelled')) {
            return;
        }

        const result = timed.done ? timed.value : null;
        if (result === null) {
            pollError.value = `Sunucu ${POLL_TIMEOUT_MS / 1000} sn içinde yanıt vermedi.`;
            failures.value++;
        } else if (result.ok) {
            pollError.value = null;
            failures.value = 0;
            if (order.accept(ticket, result.data)) {
                delivery.value = result.data;
                updatedAt.value = new Date();
            }
        } else if (result.status === 404) {
            loadError.value = 'Kampanya bulunamadı.';
        } else {
            // Keep showing the last known state and keep asking.
            pollError.value = result.error.message;
            failures.value++;
        }

        schedule();
    }

    function schedule(): void {
        clearTimeout(timer);
        polling.value = !disposed && loadError.value === null && !settled.value;
        if (polling.value) {
            timer = setTimeout(() => void refresh(), nextPollDelay(POLL_MS, failures.value));
        }
    }

    /**
     * Cancels the scheduled delivery (DECISIONS.md §24). Whatever the answer, the dashboard then asks for the current
     * state: an answer that never came may still have cancelled it, and asking again is safe.
     */
    async function cancelSchedule(): Promise<void> {
        cancelling.value = true;
        cancelNotice.value = null;
        const result = await api<Delivery>('POST', `/api/campaigns/${id}/schedule-cancellation`, {});
        if (disposed) {
            return;
        }
        cancelling.value = false;
        if (!result.ok) {
            cancelNotice.value =
                result.status === 0 || result.status >= 500 || result.error.code === 'unreadable_answer'
                    ? { kind: 'info', message: 'İptal isteğinin cevabı alınamadı; güncel durum aşağıda.' }
                    : { kind: 'error', message: `İptal edilmedi: ${result.error.message}` };
        }
        await refresh();
    }

    function dispose(): void {
        disposed = true;
        polling.value = false;
        clearTimeout(timer);
        current?.abort();
    }

    return {
        delivery,
        loadError,
        pollError,
        failures,
        updatedAt,
        polling,
        settled,
        cancelling,
        cancelNotice,
        refresh,
        cancelSchedule,
        dispose,
    };
}
