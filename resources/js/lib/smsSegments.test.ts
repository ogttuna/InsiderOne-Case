import { describe, expect, it } from 'vitest';
import examples from '../../../tests/Fixtures/sms-segments.json';
import { smsSegments } from '@/lib/smsSegments';

describe('SMS transport estimates (same fixture as PHP)', () => {
    it.each(examples)('$note', ({ parts, expected }) => {
        expect(smsSegments(parts.map(({ text, repeat }) => text.repeat(repeat)).join(''))).toEqual(expected);
    });
});
