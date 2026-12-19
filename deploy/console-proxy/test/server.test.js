import assert from 'node:assert/strict';
import { spawn, spawnSync } from 'node:child_process';
import { once } from 'node:events';
import { test } from 'node:test';
import { fileURLToPath } from 'node:url';

const entrypoint = fileURLToPath(new URL('../src/server.js', import.meta.url));
const environment = {
    ...process.env,
    PANEL_URL: 'http://panel.example.com',
    CONSOLE_PROXY_SECRET: 'test-secret',
    HOST: '127.0.0.1',
    PORT: '0',
};

test('production refuses an empty origin allowlist', () => {
    for (const origins of ['', ' , ', ' / ']) {
        const child = spawnSync(process.execPath, [entrypoint], {
            env: { ...environment, NODE_ENV: 'production', ALLOWED_ORIGINS: origins },
            encoding: 'utf8',
            timeout: 5000,
        });

        assert.equal(child.status, 1);
        assert.match(child.stderr, /ALLOWED_ORIGINS must be set in production/);
    }
});

for (const [mode, origins] of [
    ['development', ''],
    ['production', 'https://panel.example.com/'],
]) {
    test(`${mode} starts with its expected origin configuration`, { timeout: 5000 }, async (t) => {
        const child = spawn(process.execPath, [entrypoint], {
            env: { ...environment, NODE_ENV: mode, ALLOWED_ORIGINS: origins },
            stdio: ['ignore', 'pipe', 'pipe'],
        });
        t.after(() => child.kill());

        const output = await Promise.race([
            once(child.stdout, 'data').then(([data]) => data.toString()),
            once(child, 'exit').then(([code]) => {
                assert.fail(`Console proxy exited before listening (${code}).`);
            }),
        ]);

        assert.match(output, /console proxy listening/);
        const exited = once(child, 'exit');
        child.kill('SIGTERM');
        await exited;
    });
}
