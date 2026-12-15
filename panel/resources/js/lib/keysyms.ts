/**
 * Physical key positions for common guest layouts. Levels are unmodified,
 * Shift, AltGr and Shift+AltGr. Dead keys and compose sequences are handled
 * by the guest; the clipboard is the Unicode path for arbitrary text.
 */

export const CONSOLE_KEYBOARDS = [
    { value: 'us', label: 'English (US)' },
    { value: 'gb', label: 'English (UK)' },
    { value: 'tr-q', label: 'Turkish (Q)' },
    { value: 'tr-f', label: 'Turkish (F)' },
    { value: 'de', label: 'German (QWERTZ)' },
    { value: 'fr', label: 'French (AZERTY)' },
] as const;

export type ConsoleKeyboard = (typeof CONSOLE_KEYBOARDS)[number]['value'];
export type KeyPress = {
    keysym: number;
    code: string;
    shift: boolean;
    altGr: boolean;
};

export const XK_SHIFT_L = 0xffe1;
export const XK_ISO_LEVEL3_SHIFT = 0xfe03;

type Layout = Record<string, readonly (string | null)[]>;

const letters: Layout = Object.fromEntries(
    Array.from('abcdefghijklmnopqrstuvwxyz', (letter) => [
        'Key' + letter.toUpperCase(),
        [letter, letter.toUpperCase()],
    ]),
);
const us: Layout = {
    ...letters,
    ...Object.fromEntries(
        Array.from('0123456789', (digit, index) => [
            'Digit' + digit,
            [digit, Array.from(')!@#$%^&*(')[index]],
        ]),
    ),
    Backquote: ['`', '~'],
    Minus: ['-', '_'],
    Equal: ['=', '+'],
    BracketLeft: ['[', '{'],
    BracketRight: [']', '}'],
    Backslash: ['\\', '|'],
    Semicolon: [';', ':'],
    Quote: ["'", '"'],
    Comma: [',', '<'],
    Period: ['.', '>'],
    Slash: ['/', '?'],
    Space: [' '],
};

const turkishDigits: Layout = {
    Digit3: ['3', '^', '#', '³'],
    Digit6: ['6', '&', '¾'],
    Digit8: ['8', '(', '['],
    Digit9: ['9', ')', ']', '±'],
    Digit0: ['0', '=', '}', '°'],
    Equal: ['-', '_', '|'],
    IntlBackslash: ['<', '>', '|', '¦'],
};

const layouts: Record<ConsoleKeyboard, Layout> = {
    us,
    gb: {
        ...us,
        Backquote: ['`', '¬', '|'],
        Digit2: ['2', '"', '²'],
        Digit3: ['3', '£', '³'],
        Digit4: ['4', '$', '€'],
        Quote: ["'", '@'],
        Backslash: ['#', '~'],
        IntlBackslash: ['\\', '|'],
    },
    'tr-q': {
        ...us,
        ...turkishDigits,
        Backquote: ['"', 'é', '<', '°'],
        Digit1: ['1', '!', '>', '¡'],
        Digit2: ['2', "'", '£', '²'],
        Digit4: ['4', '+', '$', '¼'],
        Digit7: ['7', '/', '{'],
        Minus: ['*', '?', '\\', '¿'],
        KeyQ: ['q', 'Q', '@'],
        KeyE: ['e', 'E', '€'],
        KeyT: ['t', 'T', '₺'],
        KeyU: ['u', 'U', 'û', 'Û'],
        KeyI: ['ı', 'I', 'î', 'Î'],
        KeyO: ['o', 'O', 'ô', 'Ô'],
        BracketLeft: ['ğ', 'Ğ'],
        BracketRight: ['ü', 'Ü', '~'],
        KeyA: ['a', 'A', 'â', 'Â'],
        KeyS: ['s', 'S', 'ß'],
        Semicolon: ['ş', 'Ş'],
        Quote: ['i', 'İ', "'"],
        Backslash: [',', ';', '`'],
        Comma: ['ö', 'Ö', '×'],
        Period: ['ç', 'Ç', '·', '÷'],
        Slash: ['.', ':'],
    },
    'tr-f': {
        ...us,
        ...turkishDigits,
        Backquote: ['+', '*', '¬', '±'],
        Digit1: ['1', '!', '¹', '¡'],
        Digit2: ['2', '"', '²'],
        Digit4: ['4', '$', '¼'],
        Digit7: ['7', "'", '{'],
        Minus: ['/', '?', '\\', '¿'],
        KeyQ: ['f', 'F', '@'],
        KeyW: ['g', 'G'],
        KeyE: ['ğ', 'Ğ'],
        KeyR: ['ı', 'I', '¶'],
        KeyT: ['o', 'O', 'ô', 'Ô'],
        KeyY: ['d', 'D', '¥'],
        KeyU: ['r', 'R', '®'],
        KeyI: ['n', 'N'],
        KeyO: ['h', 'H', '°'],
        KeyP: ['p', 'P', '£'],
        BracketLeft: ['q', 'Q'],
        BracketRight: ['w', 'W', '~'],
        KeyA: ['u', 'U', 'û', 'Û'],
        KeyS: ['i', 'İ', 'î', 'Î'],
        KeyD: ['e', 'E', '€'],
        KeyF: ['a', 'A', 'â', 'Â'],
        KeyG: ['ü', 'Ü', 'û', 'Û'],
        KeyH: ['t', 'T', '₺'],
        KeyJ: ['k', 'K'],
        KeyK: ['m', 'M', 'µ'],
        KeyL: ['l', 'L'],
        Semicolon: ['y', 'Y'],
        Quote: ['ş', 'Ş', '#'],
        Backslash: ['x', 'X', '`'],
        KeyZ: ['j', 'J', '«', '<'],
        KeyX: ['ö', 'Ö', '»', '>'],
        KeyC: ['v', 'V', '“'],
        KeyV: ['c', 'C', '¢', '©'],
        KeyB: ['ç', 'Ç', '”'],
        KeyN: ['z', 'Z'],
        KeyM: ['s', 'S', '§'],
        Comma: ['b', 'B', '×'],
        Period: ['.', ':', '÷'],
        Slash: [',', ';', '·'],
    },
    de: {
        ...us,
        Backquote: [null, '°', '′', '″'],
        Digit2: ['2', '"', '²'],
        Digit3: ['3', '§', '³', '£'],
        Digit6: ['6', '&', '¬'],
        Digit7: ['7', '/', '{'],
        Digit8: ['8', '(', '['],
        Digit9: ['9', ')', ']'],
        Digit0: ['0', '=', '}'],
        Minus: ['ß', '?', '\\', '¿'],
        Equal: [],
        KeyQ: ['q', 'Q', '@'],
        KeyE: ['e', 'E', '€'],
        KeyY: ['z', 'Z'],
        BracketLeft: ['ü', 'Ü'],
        BracketRight: ['+', '*', '~'],
        Semicolon: ['ö', 'Ö'],
        Quote: ['ä', 'Ä'],
        Backslash: ['#', "'"],
        IntlBackslash: ['<', '>', '|'],
        KeyZ: ['y', 'Y'],
        Comma: [',', ';'],
        Period: ['.', ':'],
        Slash: ['-', '_'],
    },
    fr: {
        ...us,
        Backquote: ['²', '~', '¬'],
        Digit1: ['&', '1', '¹', '¡'],
        Digit2: ['é', '2', '~'],
        Digit3: ['"', '3', '#', '£'],
        Digit4: ["'", '4', '{', '$'],
        Digit5: ['(', '5', '['],
        Digit6: ['-', '6', '|'],
        Digit7: ['è', '7', '`'],
        Digit8: ['_', '8', '\\'],
        Digit9: ['ç', '9', '^'],
        Digit0: ['à', '0', '@', '°'],
        Minus: [')', '°', ']'],
        Equal: ['=', '+', '}'],
        KeyQ: ['a', 'A', 'æ', 'Æ'],
        KeyW: ['z', 'Z'],
        KeyE: ['e', 'E', '€'],
        BracketLeft: [],
        BracketRight: ['$', '£', '¤'],
        KeyA: ['q', 'Q', '@'],
        Semicolon: ['m', 'M', 'µ'],
        Quote: ['ù', '%'],
        Backslash: ['*', 'µ'],
        IntlBackslash: ['<', '>'],
        KeyZ: ['w', 'W'],
        KeyM: [',', '?'],
        Comma: [';', '.'],
        Period: [':', '/'],
        Slash: ['!', '§'],
    },
};

const special: Record<string, KeyPress> = {
    '\n': { keysym: 0xff0d, code: 'Enter', shift: false, altGr: false },
    '\r': { keysym: 0xff0d, code: 'Enter', shift: false, altGr: false },
    '\t': { keysym: 0xff09, code: 'Tab', shift: false, altGr: false },
};

export function textToKeyPresses(
    text: string,
    layout: ConsoleKeyboard,
): KeyPress[] | null {
    const table = new Map<string, KeyPress>();
    for (const [code, levels] of Object.entries(layouts[layout])) {
        levels.forEach((char, level) => {
            if (!char) return;

            const point = char.codePointAt(0);
            if (point === undefined) return;

            const previous = table.get(char);
            if (
                previous &&
                Number(previous.altGr) * 2 + Number(previous.shift) <= level
            ) {
                return;
            }

            table.set(char, {
                keysym: point <= 0xff ? point : 0x01000000 | point,
                code,
                shift: (level & 1) !== 0,
                altGr: (level & 2) !== 0,
            });
        });
    }

    const presses: KeyPress[] = [];
    for (const char of text.normalize('NFC').replace(/\r\n/g, '\n')) {
        const key = special[char] ?? table.get(char);
        if (!key) return null;

        presses.push(key);
    }

    return presses;
}
