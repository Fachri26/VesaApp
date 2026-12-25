import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { describe, expect, it } from 'vitest';

const viteConfigPath = fileURLToPath(new URL('../../vite.config.js', import.meta.url));

describe('vite production build', () => {
    it('menonaktifkan sourcemap', () => {
        const config = readFileSync(viteConfigPath, 'utf8');

        expect(config).toMatch(/sourcemap:\s*false/);
    });
});
