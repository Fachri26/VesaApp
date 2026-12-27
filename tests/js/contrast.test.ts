import { describe, expect, it } from 'vitest';

const COLORS = {
    background: '#eef1f6',
    panel: '#f6f8fb',
    surface: '#ffffff',
    text: '#131a2b',
    textMuted: '#566074',
    textFaint: '#646e82',
    primary: '#1e3a8a',
    primaryDeep: '#172554',
    onPrimary: '#ffffff',
    accent: '#7cc7f0',
    accentSoft: '#e6f4fd',
    accentStrong: '#075985',
    yellow: '#facc15',
    onYellow: '#172554',
    dangerSolid: '#b91c1c',
    successBg: '#dcfce7',
    successFg: '#166534',
    warningBg: '#fef9c3',
    warningFg: '#854d0e',
    dangerBg: '#fee2e2',
    dangerFg: '#991b1b',
    infoBg: '#dbeafe',
    infoFg: '#1e40af',
    neutralBg: '#f3f4f6',
    neutralFg: '#374151',
} as const;

type ColorName = keyof typeof COLORS;

function channel(hex: string): number {
    const value = parseInt(hex, 16) / 255;

    return value <= 0.03928 ? value / 12.92 : Math.pow((value + 0.055) / 1.055, 2.4);
}

function luminance(hex: string): number {
    const clean = hex.replace('#', '');

    return (
        0.2126 * channel(clean.slice(0, 2)) +
        0.7152 * channel(clean.slice(2, 4)) +
        0.0722 * channel(clean.slice(4, 6))
    );
}

function contrast(foreground: string, background: string): number {
    const light = Math.max(luminance(foreground), luminance(background));
    const dark = Math.min(luminance(foreground), luminance(background));

    return (light + 0.05) / (dark + 0.05);
}

const PAIRS: Array<[ColorName, ColorName]> = [
    ['text', 'background'],
    ['text', 'surface'],
    ['text', 'panel'],
    ['text', 'accentSoft'],
    ['textMuted', 'background'],
    ['textMuted', 'surface'],
    ['textMuted', 'panel'],
    ['textFaint', 'background'],
    ['textFaint', 'surface'],
    ['onPrimary', 'primary'],
    ['onPrimary', 'primaryDeep'],
    ['onPrimary', 'dangerSolid'],
    ['primary', 'surface'],
    ['primary', 'accentSoft'],
    ['accentStrong', 'accentSoft'],
    ['accentStrong', 'surface'],
    ['onYellow', 'yellow'],
    ['successFg', 'successBg'],
    ['warningFg', 'warningBg'],
    ['dangerFg', 'dangerBg'],
    ['infoFg', 'infoBg'],
    ['neutralFg', 'neutralBg'],
];

describe('kontras token DESIGN.md', () => {
    it('semua pasangan teks/latar yang dipakai memenuhi WCAG AA minimal 4,5:1', () => {
        const failures: string[] = [];

        for (const [foreground, background] of PAIRS) {
            const ratio = contrast(COLORS[foreground], COLORS[background]);

            if (ratio < 4.5) {
                failures.push(`${foreground} di atas ${background}: ${ratio.toFixed(2)}:1`);
            }
        }

        expect(failures).toEqual([]);
    });

    it('tidak memakai teks putih di atas accent dan accent bukan untuk teks utama', () => {
        expect(contrast(COLORS.onPrimary, COLORS.accent)).toBeLessThan(4.5);
        expect(contrast(COLORS.accent, COLORS.surface)).toBeLessThan(4.5);
    });
});
