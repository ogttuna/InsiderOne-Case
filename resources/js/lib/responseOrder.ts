/**
 * Decides whether a response may replace what the screen shows. Requests overlap (a reload on tab focus, a save,
 * an approval, a poll), and their answers can arrive in any order. An answer is shown only if
 *
 * - it describes a state at least as far along as the one shown (`progress`, compared element by element: a later
 *   revision, an approval, more finished messages), and
 * - when it is equally far along, its request was issued after the one shown.
 *
 * So a late answer can never take the screen back: neither one issued earlier, nor one the server computed before a
 * change that the screen already shows.
 */
export interface ResponseOrder<T> {
    /** Call when sending a request; pass the ticket to accept() with its answer. */
    issue(): number;
    /** True when the answer is to be shown; it then becomes the one to beat. */
    accept(ticket: number, value: T): boolean;
}

export function responseOrder<T>(progress: (value: T) => readonly number[]): ResponseOrder<T> {
    let issued = 0;
    let shownTicket = 0;
    let shownProgress: readonly number[] | null = null;

    return {
        issue: () => ++issued,
        accept(ticket, value) {
            const next = progress(value);
            const order = shownProgress === null ? 1 : compare(next, shownProgress);
            if (order < 0 || (order === 0 && ticket < shownTicket)) {
                return false;
            }
            shownProgress = next;
            shownTicket = Math.max(shownTicket, ticket);
            return true;
        },
    };
}

function compare(a: readonly number[], b: readonly number[]): number {
    for (let i = 0; i < Math.max(a.length, b.length); i++) {
        const difference = (a[i] ?? 0) - (b[i] ?? 0);
        if (difference !== 0) {
            return Math.sign(difference);
        }
    }
    return 0;
}
