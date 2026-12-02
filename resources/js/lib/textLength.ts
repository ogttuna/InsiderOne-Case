const graphemes = new Intl.Segmenter('tr', { granularity: 'grapheme' });

/**
 * Counts characters the way a reader sees them: NFC-normalised grapheme clusters, so "Ş", "👋🏽", "👨‍👩‍👧" and "🇹🇷"
 * each count as one. The backend counts the same way (App\Support\TextLength) and has the final say; both are
 * tested against tests/Fixtures/text-length.json.
 */
export function textLength(text: string): number {
    let count = 0;
    for (const segment of graphemes.segment(text.normalize('NFC'))) {
        void segment;
        count++;
    }
    return count;
}
