import { describe, expect, it } from 'vitest';
import { promptScale } from './prompt-scale';

describe('promptScale', () => {
    it('writes a letter, a syllable and a short word whole size', () => {
        expect(promptScale('Ə')).toBe(1);
        expect(promptScale('PÜ')).toBe(1);
        expect(promptScale('zebra')).toBe(1);
    });

    it('writes a longer word smaller, step by step', () => {
        expect(promptScale('ceyran')).toBe(0.85);
        expect(promptScale('pinqvin')).toBe(0.85);
        expect(promptScale('portağal')).toBe(0.7);
        expect(promptScale('kərtənkələ')).toBe(0.58);
        expect(promptScale('triseratops')).toBe(0.58);
    });

    it('counts letters, not bytes', () => {
        expect(promptScale('çiçək')).toBe(1);
        expect(promptScale('şüşəə')).toBe(1);
    });
});
