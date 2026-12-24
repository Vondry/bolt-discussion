import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';

const scss = await readFile(new URL('../../assets/discussion.scss', import.meta.url), 'utf8');

const color = (name) => {
    const [, hex] = scss.match(new RegExp(`--bd-color-${name}: #([0-9a-f]{6});`)) ?? [];
    assert.ok(hex, `--bd-color-${name} is a hex colour`);
    return [0, 2, 4].map((i) => parseInt(hex.slice(i, i + 2), 16));
};

const luminance = (rgb) => rgb
    .map((value) => value / 255)
    .map((value) => (value <= 0.04045 ? value / 12.92 : ((value + 0.055) / 1.055) ** 2.4))
    .reduce((sum, value, i) => sum + value * [0.2126, 0.7152, 0.0722][i], 0);

const contrast = (a, b) => {
    const [light, dark] = [luminance(a), luminance(b)].sort((x, y) => y - x);
    return (light + 0.05) / (dark + 0.05);
};

// WCAG 2.1 AA for text below 24 px. Reply forms have the alternative surface.
for (const [text, background] of [
    ['danger', 'surface'],
    ['danger', 'surface-alt'],
    ['accent', 'surface'],
    ['accent', 'surface-alt'],
    ['accent-contrast', 'accent'],
    ['muted', 'surface'],
    ['muted', 'surface-alt'],
    ['text', 'surface-alt'],
    ['pending-text', 'pending-bg'],
]) {
    test(`default colours: ${text} on ${background} is readable`, () => {
        const ratio = contrast(color(text), color(background));
        assert.ok(ratio >= 4.5, `${ratio.toFixed(2)}:1`);
    });
}
