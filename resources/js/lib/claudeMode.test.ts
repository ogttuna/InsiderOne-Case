import { describe, expect, it } from 'vitest';
import { claudeMode, claudeModeText } from '@/lib/claudeMode';

describe('claudeMode', () => {
    it('reads the mode, the model and whether it can be used from the page', () => {
        const meta = { content: 'real', dataset: { model: 'claude-sonnet-5-5', ready: 'true' } };
        expect(claudeMode(meta)).toEqual({ mode: 'real', model: 'claude-sonnet-5-5', ready: true });
        expect(claudeMode(null)).toEqual({ mode: 'unknown', model: '', ready: false });
    });

    it('never presents the fake service as Claude', () => {
        expect(claudeModeText({ mode: 'fake', model: 'claude-sonnet-5-5', ready: true }).label).toBe('Mock');
        expect(claudeModeText({ mode: 'real', model: 'claude-sonnet-5-5', ready: true }).detail).toContain(
            'claude-sonnet-5-5',
        );
        expect(claudeModeText({ mode: 'real', model: 'x', ready: false }).detail).toContain('anahtarı tanımlı değil');
        expect(claudeModeText(claudeMode(null)).label).toBe('Bilinmeyen mod');
    });
});
