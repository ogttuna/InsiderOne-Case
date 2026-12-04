/**
 * Scheduling a delivery at approval (DECISIONS.md §24). The marketer picks a date and time on their own clock, and
 * the screen always names that clock: the browser's time zone and its offset from UTC at the chosen moment (summer
 * time can make it differ from today's). The server gets an absolute time (UTC) and checks the same window again.
 */

/** At least a minute ahead (`delivery.schedule_min_lead_seconds`). */
export const MIN_LEAD_MS = 60_000;
/** At most 30 days ahead (`delivery.schedule_max_lead_days`). */
export const MAX_LEAD_DAYS = 30;

const DAY_MS = 86_400_000;

/** The browser's time zone, e.g. "Europe/Istanbul". */
export function browserTimeZone(): string {
    return Intl.DateTimeFormat().resolvedOptions().timeZone;
}

/** The zone's offset from UTC at that moment, e.g. "UTC+03:00". */
export function utcOffset(at: Date, timeZone: string): string {
    const name = new Intl.DateTimeFormat('en-US', { timeZone, timeZoneName: 'longOffset' })
        .formatToParts(at)
        .find((part) => part.type === 'timeZoneName')?.value;
    // "GMT" alone is an offset of zero.
    return name === undefined || name === 'GMT' ? 'UTC+00:00' : name.replace('GMT', 'UTC');
}

/** "Europe/Istanbul (UTC+03:00)": the zone with its offset at that moment. */
export function zoneLabel(at: Date, timeZone: string): string {
    return `${timeZone} (${utcOffset(at, timeZone)})`;
}

/** A moment on the given zone's clock, in Turkish, e.g. "5 Ara 2026 09:30". */
export function formatInZone(at: Date | string, timeZone: string): string {
    return new Date(at).toLocaleString('tr-TR', { timeZone, dateStyle: 'medium', timeStyle: 'short' });
}

/** The value an `<input type="datetime-local">` shows for that moment on the browser's clock, to the minute. */
export function toLocalInput(at: Date): string {
    const pad = (value: number) => String(value).padStart(2, '0');
    return (
        `${at.getFullYear()}-${pad(at.getMonth() + 1)}-${pad(at.getDate())}` +
        `T${pad(at.getHours())}:${pad(at.getMinutes())}`
    );
}

/**
 * The moment a datetime-local value means on the browser's clock; null when it is not one. A time that does not exist
 * on that day (the hour skipped when summer time starts) moves forward, as the browser's clock does: `toLocalInput`
 * of the result then differs from the value, and the screen says so.
 */
export function fromLocalInput(value: string): Date | null {
    const match = /^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2})(?::(\d{2}))?$/u.exec(value);
    if (match === null) {
        return null;
    }
    const [year = 0, month = 0, day = 0, hour = 0, minute = 0, second = 0] = match
        .slice(1)
        .map((part) => Number(part ?? 0));
    const at = new Date(year, month - 1, day, hour, minute, second);
    // Reject dates the calendar does not have (31 April), which Date would roll over.
    return Number.isNaN(at.getTime()) || at.getMonth() !== month - 1 || at.getDate() !== day ? null : at;
}

/** A suggestion for a new schedule: an hour from now, on the next quarter hour. */
export function suggestedTime(now: Date): Date {
    const at = new Date(now.getTime() + 3_600_000);
    at.setSeconds(0, 0);
    at.setMinutes(Math.ceil(at.getMinutes() / 15) * 15);
    return at;
}

/** Why `at` cannot be the delivery time, checked like the server does; null when it can. */
export function scheduleProblem(at: Date | null, now: Date): string | null {
    if (at === null) {
        return 'Gönderim için bir tarih ve saat seçin.';
    }
    if (at.getTime() < now.getTime() + MIN_LEAD_MS) {
        return 'Gönderim zamanı en az 1 dakika ileride olmalı; geçmiş ya da çok yakın bir zaman seçilemez.';
    }
    if (at.getTime() > now.getTime() + MAX_LEAD_DAYS * DAY_MS) {
        return `Gönderim zamanı en fazla ${MAX_LEAD_DAYS} gün ileride olabilir.`;
    }
    return null;
}

/** The latest moment the input offers: 30 days from now, to the minute. */
export function latestTime(now: Date): Date {
    const at = new Date(now.getTime() + MAX_LEAD_DAYS * DAY_MS);
    at.setSeconds(0, 0);
    return at;
}
