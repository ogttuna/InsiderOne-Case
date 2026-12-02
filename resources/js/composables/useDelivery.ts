import { computed, ref } from 'vue';
import { api } from '@/lib/api';
import { deliveryProgress, isSettled } from '@/lib/delivery';
import { responseOrder } from '@/lib/responseOrder';
import type { Delivery } from '@/types/delivery';

export const POLL_MS = 1500;

/**
 * Follows a campaign's delivery (R-14): asks the server every 1.5 s and stops once nothing is left to change. The
 * state is computed by the server from the messages on every request, so reloading the page simply continues.
 */
export function useDelivery(id: number) {
    const delivery = ref<Delivery | null>(null);
    const loadError = ref<string | null>(null);
    const pollError = ref<string | null>(null);
    const updatedAt = ref<Date | null>(null);
    const polling = ref(false);

    // A late answer never takes the dashboard back to fewer finished messages.
    const order = responseOrder<Delivery>(deliveryProgress);
    let timer: ReturnType<typeof setTimeout> | undefined;
    let disposed = false;

    const settled = computed(() => delivery.value !== null && isSettled(delivery.value.state));

    async function refresh(): Promise<void> {
        const ticket = order.issue();
        const result = await api<Delivery>('GET', `/api/campaigns/${id}/delivery`);
        if (disposed) {
            return;
        }

        if (result.ok) {
            pollError.value = null;
            if (order.accept(ticket, result.data)) {
                delivery.value = result.data;
                updatedAt.value = new Date();
            }
        } else if (result.status === 404) {
            loadError.value = 'Kampanya bulunamadı.';
        } else {
            // Keep showing the last known state and keep asking.
            pollError.value = result.error.message;
        }

        schedule();
    }

    function schedule(): void {
        clearTimeout(timer);
        polling.value = !disposed && loadError.value === null && !settled.value;
        if (polling.value) {
            timer = setTimeout(() => void refresh(), POLL_MS);
        }
    }

    function dispose(): void {
        disposed = true;
        polling.value = false;
        clearTimeout(timer);
    }

    return { delivery, loadError, pollError, updatedAt, polling, settled, refresh, dispose };
}
