import assert from 'node:assert/strict';
import { once } from 'node:events';
import http from 'node:http';
import net from 'node:net';
import { afterEach, test } from 'node:test';
import { WebSocket, WebSocketServer } from 'ws';
import { createPanelClient } from '../src/panel-client.js';
import { connectUpstream, createConsoleProxy } from '../src/proxy.js';

// Tickets look like the panel's: 64 letters and digits (ConsoleSessions).
const t = (name) => name.padEnd(64, '0');

const cleanup = [];

afterEach(async () => {
    while (cleanup.length > 0) {
        await cleanup.pop()();
    }
});

const silent = { info() {}, warn() {}, error() {} };

/** A fake Proxmox vncwebsocket endpoint that echoes with a prefix. */
async function startUpstream(terminalAccepts = null) {
    const handshakes = [];
    const wss = new WebSocketServer({ port: 0, handleProtocols: () => 'binary' });
    wss.on('connection', (socket, request) => {
        handshakes.push({ url: request.url, headers: request.headers });
        let authenticated = terminalAccepts === null;
        socket.on('message', (data) => {
            if (authenticated) {
                socket.send(Buffer.concat([Buffer.from('echo:'), data]));
                return;
            }
            if (!terminalAccepts || data.toString() !== 'proxmotion@pve!panel:secret\n') {
                socket.close();
                return;
            }
            authenticated = true;
            // The ack may be split and coalesced with the first terminal output.
            socket.send(Buffer.from('O'));
            socket.send(Buffer.from('Kcontainer login: '));
        });
    });
    await once(wss, 'listening');
    cleanup.push(() => new Promise((resolve) => wss.close(resolve)));

    return { wss, handshakes, url: `ws://127.0.0.1:${wss.address().port}/api2/json/nodes/pve1/qemu/100/vncwebsocket?port=5900&vncticket=secret` };
}

/** An in-memory panel: tickets map to connections, sessions to active flags. */
function fakePanel(tickets = {}) {
    const active = new Map();

    return {
        active,
        async redeem(ticket) {
            const connection = tickets[ticket] ?? null;
            delete tickets[ticket];

            return connection;
        },
        async heartbeat(session) {
            return active.get(session) ?? true;
        },
    };
}

function connection(urls, overrides = {}) {
    return {
        session: 'session-1',
        server: 'server-uuid',
        expires_at: new Date(Date.now() + 60_000).toISOString(),
        upstream: { urls, authorization: 'PVEAPIToken=proxmotion@pve!panel=token', verify_tls: true },
        ...overrides,
    };
}

async function startProxy(panel, options = {}) {
    const proxy = createConsoleProxy({ panel, logger: silent, heartbeatMs: 50, ...options });
    proxy.server.listen(0, '127.0.0.1');
    await once(proxy.server, 'listening');
    cleanup.push(() => proxy.close());

    return `ws://127.0.0.1:${proxy.server.address().port}/console-ws`;
}

async function connectClient(url) {
    const client = new WebSocket(url, ['binary']);
    const [event] = await Promise.race([
        once(client, 'open').then(() => ['open']),
        once(client, 'unexpected-response').then(([, response]) => [response.statusCode]),
    ]);
    cleanup.push(() => client.terminate());

    return { client, event };
}

test('relays bytes both ways and authenticates upstream with the token header', async () => {
    const upstream = await startUpstream();
    const panel = fakePanel({ [t('good')]: connection([upstream.url]) });
    const proxyUrl = await startProxy(panel);

    const { client, event } = await connectClient(`${proxyUrl}?ticket=${t('good')}`);
    assert.equal(event, 'open');
    assert.equal(client.protocol, 'binary');

    client.send(Buffer.from('hello'));
    const [reply] = await once(client, 'message');

    assert.equal(reply.toString(), 'echo:hello');
    assert.equal(upstream.handshakes[0].headers.authorization, 'PVEAPIToken=proxmotion@pve!panel=token');
    assert.equal(upstream.handshakes[0].headers['sec-websocket-protocol'], 'binary');
    assert.match(upstream.handshakes[0].url, /vncticket=secret/);
});

test('a ticket works only once', async () => {
    const upstream = await startUpstream();
    const proxyUrl = await startProxy(fakePanel({ [t('good')]: connection([upstream.url]) }));

    assert.equal((await connectClient(`${proxyUrl}?ticket=${t('good')}`)).event, 'open');
    assert.equal((await connectClient(`${proxyUrl}?ticket=${t('good')}`)).event, 401);
});

test('authenticates the terminal at the proxy and forwards the login banner without the acknowledgement', async () => {
    const upstream = await startUpstream(true);
    const session = connection([upstream.url]);
    session.upstream.terminal = { user: 'proxmotion@pve!panel', ticket: 'secret' };
    const proxyUrl = await startProxy(fakePanel({ [t('good')]: session }));
    const client = new WebSocket(`${proxyUrl}?ticket=${t('good')}`, ['binary']);
    cleanup.push(() => client.terminate());
    const [banner] = await once(client, 'message');
    assert.equal(banner.toString(), 'container login: ');

    client.send('0:3:ş\n');
    const [reply] = await once(client, 'message');
    assert.equal(reply.toString(), 'echo:0:3:ş\n');
});

test('reports a terminal handshake rejection without sending upstream credentials to the browser', async () => {
    const upstream = await startUpstream(false);
    const session = connection([upstream.url]);
    session.upstream.terminal = { user: 'proxmotion@pve!panel', ticket: 'secret' };
    const proxyUrl = await startProxy(fakePanel({ [t('good')]: session }));
    const client = new WebSocket(`${proxyUrl}?ticket=${t('good')}`, ['binary']);
    client.on('message', () => assert.fail('A rejected terminal must not send data'));
    cleanup.push(() => client.terminate());
    const [code, reason] = await once(client, 'close');
    assert.equal(code, 4003);
    assert.equal(reason.toString(), 'Terminal connection failed');
});

test('survives a malformed frame from a browser whose terminal connection failed', async () => {
    const upstream = await startUpstream(false);
    const session = connection([upstream.url]);
    session.upstream.terminal = { user: 'proxmotion@pve!panel', ticket: 'secret' };
    const good = await startUpstream();
    const proxyUrl = await startProxy(fakePanel({ [t('bad')]: session, [t('good')]: connection([good.url]) }));
    const { port } = new URL(proxyUrl);
    // An 'error' event nobody listens to throws and ends the whole proxy.
    const uncaught = [];
    const record = (error) => uncaught.push(error.message);
    process.on('uncaughtException', record);
    cleanup.push(() => process.off('uncaughtException', record));

    const socket = net.connect(Number(port), '127.0.0.1');
    socket.on('error', () => {});
    cleanup.push(() => socket.destroy());
    await once(socket, 'connect');
    // The upgrade and an unmasked frame, which a server must refuse, in one write.
    socket.write(
        `GET /console-ws?ticket=${t('bad')} HTTP/1.1\r\nHost: x\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Key: dGhlIHNhbXBsZSBub25jZQ==\r\nSec-WebSocket-Version: 13\r\nSec-WebSocket-Protocol: binary\r\n\r\n`,
    );
    socket.write(Buffer.from([0x81, 0x05, 0x68, 0x65, 0x6c, 0x6c, 0x6f]));
    await Promise.race([once(socket, 'close'), new Promise((resolve) => setTimeout(resolve, 1000))]);
    await new Promise((resolve) => setTimeout(resolve, 50));

    assert.deepEqual(uncaught, []);
    // Still serving.
    assert.equal((await connectClient(`${proxyUrl}?ticket=${t('good')}`)).event, 'open');
});

test('rejects unknown tickets, missing tickets and other paths', async () => {
    const proxyUrl = await startProxy(fakePanel());

    assert.equal((await connectClient(`${proxyUrl}?ticket=${t('nope')}`)).event, 401);
    assert.equal((await connectClient(proxyUrl)).event, 404);
    assert.equal((await connectClient(proxyUrl.replace('/console-ws', '/other?ticket=x'))).event, 404);
});

test('survives a client that resets its connection while the ticket is redeemed', async () => {
    let release;
    const redeeming = new Promise((resolve) => {
        release = resolve;
    });
    const upstream = await startUpstream();
    const panel = fakePanel({ [t('good')]: connection([upstream.url]) });
    const redeem = panel.redeem.bind(panel);
    panel.redeem = async (ticket) => {
        release();
        await new Promise((resolve) => setTimeout(resolve, 50));

        return redeem(ticket);
    };
    const proxyUrl = await startProxy(panel);
    const { port } = new URL(proxyUrl);

    const socket = net.connect(Number(port), '127.0.0.1');
    socket.on('error', () => {});
    await once(socket, 'connect');
    socket.write(`GET /console-ws?ticket=${t('reset')} HTTP/1.1\r\nHost: x\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Key: dGhlIHNhbXBsZSBub25jZQ==\r\nSec-WebSocket-Version: 13\r\n\r\n`);
    await redeeming;
    socket.resetAndDestroy();
    await new Promise((resolve) => setTimeout(resolve, 100));

    // Still serving.
    assert.equal((await connectClient(`${proxyUrl}?ticket=${t('good')}`)).event, 'open');
});

test('refuses sessions beyond the limit', async () => {
    const upstream = await startUpstream();
    const proxyUrl = await startProxy(fakePanel({ [t('one')]: connection([upstream.url]), [t('two')]: connection([upstream.url]) }), { maxSessions: 1 });

    assert.equal((await connectClient(`${proxyUrl}?ticket=${t('one')}`)).event, 'open');
    assert.equal((await connectClient(`${proxyUrl}?ticket=${t('two')}`)).event, 503);
});

test('rejects expired sessions', async () => {
    const upstream = await startUpstream();
    const expired = connection([upstream.url], { expires_at: new Date(Date.now() - 1000).toISOString() });
    const proxyUrl = await startProxy(fakePanel({ [t('old')]: expired }));

    assert.equal((await connectClient(`${proxyUrl}?ticket=${t('old')}`)).event, 401);
    assert.equal(upstream.handshakes.length, 0);
});

test('counts the seconds left from here when the clocks differ', async () => {
    const upstream = await startUpstream();
    // The panel is 41 minutes behind this host: by the date alone, the session would be over.
    const running = connection([upstream.url], { expires_at: new Date(Date.now() - 41 * 60_000).toISOString(), expires_in: 60 });
    const over = connection([upstream.url], { expires_at: new Date(Date.now() + 60_000).toISOString(), expires_in: 0 });
    const proxyUrl = await startProxy(fakePanel({ [t('running')]: running, [t('over')]: over }));

    assert.equal((await connectClient(`${proxyUrl}?ticket=${t('running')}`)).event, 'open');
    assert.equal((await connectClient(`${proxyUrl}?ticket=${t('over')}`)).event, 401);
});

test('fails over to the next cluster host', async () => {
    const upstream = await startUpstream();
    const proxyUrl = await startProxy(fakePanel({ [t('good')]: connection(['ws://127.0.0.1:1/unreachable', upstream.url]) }));

    const { event } = await connectClient(`${proxyUrl}?ticket=${t('good')}`);

    assert.equal(event, 'open');
    assert.equal(upstream.handshakes.length, 1);
});

test('leaves time for the next cluster host when one does not answer', async () => {
    const upstream = await startUpstream();
    const sockets = new Set();
    const hung = net.createServer((socket) => {
        sockets.add(socket);
        socket.on('error', () => {});
    });
    hung.listen(0, '127.0.0.1');
    await once(hung, 'listening');

    try {
        const urls = [`ws://127.0.0.1:${hung.address().port}/silent`, upstream.url];
        const proxyUrl = await startProxy(fakePanel({ [t('good')]: connection(urls) }), { upstreamTimeoutMs: 600 });

        assert.equal((await connectClient(`${proxyUrl}?ticket=${t('good')}`)).event, 'open');
    } finally {
        sockets.forEach((socket) => socket.destroy());
        hung.close();
    }
});

test('a host shares its time between the handshake and the terminal sign-in', async () => {
    // It answers the handshake late and the sign-in never.
    const late = http.createServer();
    const wss = new WebSocketServer({ noServer: true });
    late.on('upgrade', (request, socket, head) => setTimeout(() => wss.handleUpgrade(request, socket, head, () => {}), 300));
    late.listen(0, '127.0.0.1');
    await once(late, 'listening');
    const started = Date.now();

    try {
        await assert.rejects(connectUpstream({ urls: [`ws://127.0.0.1:${late.address().port}/late`], authorization: 'x', terminal: { user: 'u', ticket: 't' } }, 500));
        assert.ok(Date.now() - started < 700, `${Date.now() - started} ms`);
    } finally {
        wss.clients.forEach((client) => client.terminate());
        late.closeAllConnections();
        late.close();
    }
});

test('answers 502 when no host is reachable', async () => {
    const proxyUrl = await startProxy(fakePanel({ [t('good')]: connection(['ws://127.0.0.1:1/unreachable']) }));

    assert.equal((await connectClient(`${proxyUrl}?ticket=${t('good')}`)).event, 502);
});

test('closes the session when the panel ends it', async () => {
    const upstream = await startUpstream();
    const panel = fakePanel({ [t('good')]: connection([upstream.url]) });
    const proxyUrl = await startProxy(panel);

    const { client } = await connectClient(`${proxyUrl}?ticket=${t('good')}`);
    panel.active.set('session-1', false);
    const [code] = await once(client, 'close');

    assert.equal(code, 4001);
});

test('closes the session when it expires', async () => {
    const upstream = await startUpstream();
    const shortLived = connection([upstream.url], { expires_at: new Date(Date.now() + 200).toISOString() });
    const proxyUrl = await startProxy(fakePanel({ [t('good')]: shortLived }), { heartbeatMs: 10_000 });

    const { client } = await connectClient(`${proxyUrl}?ticket=${t('good')}`);
    const [code] = await once(client, 'close');

    assert.equal(code, 4000);
});

test('closes the session when the panel stays unreachable', async () => {
    const upstream = await startUpstream();
    const panel = fakePanel({ [t('good')]: connection([upstream.url]) });
    panel.heartbeat = async () => {
        throw new Error('down');
    };
    const proxyUrl = await startProxy(panel);

    const { client } = await connectClient(`${proxyUrl}?ticket=${t('good')}`);
    const [code] = await once(client, 'close');

    assert.equal(code, 4002);
});

test('panel client sends the secret and maps 404 to null', async () => {
    const calls = [];
    const fetchImpl = async (url, init) => {
        calls.push({ url, init });

        return url.endsWith('/redeem')
            ? new Response('{}', { status: 404 })
            : new Response(JSON.stringify({ active: true }), { status: 200 });
    };
    const panel = createPanelClient({ baseUrl: 'http://panel.test/', secret: 's3cret', fetchImpl });

    assert.equal(await panel.redeem('t'), null);
    assert.equal(await panel.heartbeat('s'), true);
    assert.equal(calls[0].url, 'http://panel.test/internal/console/redeem');
    assert.equal(calls[0].init.headers['X-Console-Proxy-Secret'], 's3cret');
    assert.deepEqual(JSON.parse(calls[1].init.body), { session: 's' });
});

test('never asks the panel about requests that cannot be a console', async () => {
    const panel = fakePanel({ [t('good')]: connection(['ws://127.0.0.1:1/unused']) });
    const asked = [];
    const redeem = panel.redeem.bind(panel);
    panel.redeem = async (ticket) => {
        asked.push(ticket);

        return redeem(ticket);
    };
    const proxyUrl = await startProxy(panel);
    const { port } = new URL(proxyUrl);

    // Not a ticket of the panel: too short, too long, other characters.
    for (const ticket of ['good', t('good') + 'x', `${'a'.repeat(63)}-`, encodeURIComponent(`${'a'.repeat(63)}'`)]) {
        assert.equal((await connectClient(`${proxyUrl}?ticket=${ticket}`)).event, 401);
    }

    // A handshake of another WebSocket version, or not a GET.
    for (const request of [
        `GET /console-ws?ticket=${t('good')} HTTP/1.1\r\nHost: x\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Key: dGhlIHNhbXBsZSBub25jZQ==\r\nSec-WebSocket-Version: 8\r\n\r\n`,
        `POST /console-ws?ticket=${t('good')} HTTP/1.1\r\nHost: x\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Key: dGhlIHNhbXBsZSBub25jZQ==\r\nSec-WebSocket-Version: 13\r\nContent-Length: 0\r\n\r\n`,
    ]) {
        const socket = net.connect(Number(port), '127.0.0.1');
        socket.on('error', () => {});
        await once(socket, 'connect');
        socket.write(request);
        const [answer] = await once(socket, 'data');
        assert.match(answer.toString(), /^HTTP\/1\.1 400 /);
        socket.destroy();
    }

    assert.deepEqual(asked, []);
});

test('rejects disallowed or missing origins when allowedOrigins is configured', async () => {
    const panel = fakePanel({ [t('origin')]: connection(['ws://127.0.0.1:1/unused']) });
    const asked = [];
    const redeem = panel.redeem.bind(panel);
    panel.redeem = async (ticket) => {
        asked.push(ticket);

        return redeem(ticket);
    };
    const proxyUrl = await startProxy(panel, { allowedOrigins: ['https://panel.example.com'] });
    const { port } = new URL(proxyUrl);

    for (const originHeader of ['', 'Origin: https://evil.example\r\n']) {
        const socket = net.connect(Number(port), '127.0.0.1');
        socket.on('error', () => {});
        await once(socket, 'connect');
        socket.write(
            `GET /console-ws?ticket=${t('origin')} HTTP/1.1\r\nHost: x\r\n${originHeader}Upgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Key: dGhlIHNhbXBsZSBub25jZQ==\r\nSec-WebSocket-Version: 13\r\n\r\n`,
        );
        const [answer] = await once(socket, 'data');
        assert.match(answer.toString(), /^HTTP\/1\.1 403 /);
        socket.destroy();
    }

    assert.deepEqual(asked, []);
});

test('normalizes trailing slashes in configured allowedOrigins', async () => {
    const upstream = await startUpstream();
    const panel = fakePanel({ [t('slash')]: connection([upstream.url]) });
    const proxyUrl = await startProxy(panel, { allowedOrigins: ['https://panel.example.com/'] });

    const client = new WebSocket(`${proxyUrl}?ticket=${t('slash')}`, ['binary'], {
        origin: 'https://panel.example.com',
    });
    const [event] = await Promise.race([
        once(client, 'open').then(() => ['open']),
        once(client, 'unexpected-response').then(([, response]) => [response.statusCode]),
    ]);
    cleanup.push(() => client.terminate());

    assert.equal(event, 'open');
});
