import assert from 'node:assert/strict';
import { readFile, stat } from 'node:fs/promises';
import test from 'node:test';

const built = (file) => new URL(`../../public/build/${file}`, import.meta.url);

// It is a module script: every browser that runs it has what core-js would add.
test('the built script contains no polyfills', async () => {
    const { size } = await stat(built('discussion.js'));

    assert.ok(size < 30 * 1024, `${size} bytes`);
    assert.doesNotMatch(await readFile(built('discussion.js'), 'utf8'), /core-js/);
});

test('messages for screen readers are not visible', async () => {
    assert.match(await readFile(built('discussion.css'), 'utf8'), /\.bolt-discussion__status\{[^}]*clip-path:inset\(50%\)/);
});
