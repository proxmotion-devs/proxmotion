import { describe, expect, it } from 'vite-plus/test';
import { textToKeyPresses } from './keysyms';

describe('console keyboard layouts', () => {
    it('plans the guest’s physical keys and modifiers for the selected layout', () => {
        expect(textToKeyPresses('@', 'us')).toEqual([
            { keysym: 0x40, code: 'Digit2', shift: true, altGr: false },
        ]);
        expect(textToKeyPresses('@', 'gb')).toEqual([
            { keysym: 0x40, code: 'Quote', shift: true, altGr: false },
        ]);
        expect(textToKeyPresses('a', 'fr')?.[0]?.code).toBe('KeyQ');
        expect(textToKeyPresses('z', 'de')?.[0]?.code).toBe('KeyY');
    });

    it('handles Turkish case pairs and AltGr in Q and F layouts', () => {
        const q = textToKeyPresses('şĞ@ıİ', 'tr-q');
        expect(q?.map((press) => press.code)).toEqual([
            'Semicolon',
            'BracketLeft',
            'KeyQ',
            'KeyI',
            'Quote',
        ]);
        expect(q?.[2]?.altGr).toBe(true);
        expect(q?.[4]?.shift).toBe(true);
        expect(
            textToKeyPresses('şĞ@ıİ', 'tr-f')?.map((press) => press.code),
        ).toEqual(['Quote', 'KeyE', 'KeyQ', 'KeyR', 'KeyS']);
    });

    it('normalizes composed accents, CRLF and tabs', () => {
        expect(
            textToKeyPresses('e\u0301\r\n\t', 'fr')?.map((press) => press.code),
        ).toEqual(['Digit2', 'Enter', 'Tab']);
    });

    it('rejects the entire sequence when the layout cannot type a character', () => {
        expect(textToKeyPresses('ağ🙂', 'us')).toBeNull();
        expect(textToKeyPresses('a\u0007', 'us')).toBeNull();
    });
});
