import { describe, expect, it } from 'vitest';
import examples from '../../../tests/Fixtures/text-length.json';
import { textLength } from '@/lib/textLength';

// The backend runs the same examples (tests/Unit/TextLengthTest.php): screen and server must agree.
describe('textLength', () => {
    it.each(examples)('counts "$note" as $length', ({ text, length }) => {
        expect(textLength(text)).toBe(length);
    });
});
