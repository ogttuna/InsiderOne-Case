import { describe, expect, it } from 'vitest';
import {
    formatInZone,
    fromLocalInput,
    latestTime,
    scheduleProblem,
    suggestedTime,
    toLocalInput,
    utcOffset,
    zoneLabel,
} from './schedule';

describe('the time zone shown with a scheduled time', () => {
    it('names the offset from UTC at that moment, summer time included', () => {
        expect(utcOffset(new Date('2026-12-05T06:30:00Z'), 'Europe/Istanbul')).toBe('UTC+03:00');
        expect(utcOffset(new Date('2027-01-15T12:00:00Z'), 'America/New_York')).toBe('UTC-05:00');
        expect(utcOffset(new Date('2027-07-15T12:00:00Z'), 'America/New_York')).toBe('UTC-04:00');
        expect(utcOffset(new Date('2027-07-15T12:00:00Z'), 'UTC')).toBe('UTC+00:00');
        expect(utcOffset(new Date('2027-01-15T12:00:00Z'), 'Asia/Kolkata')).toBe('UTC+05:30');
    });

    it('shows the moment on that zone’s clock with the zone named', () => {
        const at = new Date('2026-12-05T06:30:00Z');
        expect(formatInZone(at, 'Europe/Istanbul')).toContain('09:30');
        expect(formatInZone(at.toISOString(), 'America/New_York')).toContain('01:30');
        expect(zoneLabel(at, 'Europe/Istanbul')).toBe('Europe/Istanbul (UTC+03:00)');
    });
});

describe('the date and time field', () => {
    it('reads a value on the browser’s clock and writes it back the same', () => {
        const at = fromLocalInput('2026-12-05T09:30');
        expect(at).not.toBeNull();
        expect([at?.getFullYear(), at?.getMonth(), at?.getDate(), at?.getHours(), at?.getMinutes()]).toEqual([
            2026, 11, 5, 9, 30,
        ]);
        expect(toLocalInput(at as Date)).toBe('2026-12-05T09:30');
        expect(fromLocalInput('2026-12-05T09:30:15')?.getSeconds()).toBe(15);
    });

    it('refuses what is not a date and time', () => {
        for (const value of ['', 'yarın', '2026-12-05', '2026-12-05 09:30', '2026-02-31T09:30', '2026-13-01T09:30']) {
            expect(fromLocalInput(value), value).toBeNull();
        }
    });

    it('suggests an hour ahead on a quarter hour and offers at most 30 days', () => {
        const now = new Date(2026, 11, 1, 18, 7, 42);
        expect(toLocalInput(suggestedTime(now))).toBe('2026-12-01T19:15');
        expect(toLocalInput(suggestedTime(new Date(2026, 11, 1, 23, 50)))).toBe('2026-12-02T01:00');
        expect(latestTime(now).getTime() - now.getTime()).toBeLessThanOrEqual(30 * 86_400_000);
    });
});

describe('the window a delivery may be scheduled in', () => {
    const now = new Date('2026-12-01T15:30:00Z');
    const at = (ms: number) => new Date(now.getTime() + ms);

    it('is from a minute to 30 days ahead, as on the server', () => {
        expect(scheduleProblem(at(60_000), now)).toBeNull();
        expect(scheduleProblem(at(30 * 86_400_000), now)).toBeNull();
        expect(scheduleProblem(at(59_999), now)).toContain('en az 1 dakika');
        expect(scheduleProblem(at(-3_600_000), now)).toContain('en az 1 dakika');
        expect(scheduleProblem(at(30 * 86_400_000 + 1), now)).toContain('en fazla 30 gün');
        expect(scheduleProblem(null, now)).toContain('tarih ve saat seçin');
    });
});
