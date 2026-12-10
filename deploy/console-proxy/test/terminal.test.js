import assert from 'node:assert/strict';
import { EventEmitter } from 'node:events';
import { test } from 'node:test';
import { authenticateTerminal } from '../src/terminal.js';

function fakeUpstream() {
    const socket = new EventEmitter();
    socket.sent = [];
    socket.send = (data, callback) => {
        socket.sent.push(String(data));
        callback?.();
    };

    return socket;
}

test('the terminal output buffered before the browser attaches is sent to it', async () => {
    const upstream = fakeUpstream();
    const authenticated = authenticateTerminal(upstream, { user: 'proxmotion@pve!panel', ticket: 'secret' }, 1000);
    upstream.emit('message', Buffer.from('OKlogin: '), true);
    const flush = await authenticated;
    upstream.emit('message', Buffer.from('more'), true);

    const received = [];
    flush({ send: (chunk) => received.push(chunk.toString()) });

    assert.deepEqual(upstream.sent, ['proxmotion@pve!panel:secret\n']);
    assert.deepEqual(received, ['login: ', 'more']);
    assert.equal(upstream.listenerCount('message'), 0);
});

test('without a browser the buffered output is dropped and the listener removed', async () => {
    const upstream = fakeUpstream();
    const authenticated = authenticateTerminal(upstream, { user: 'proxmotion@pve!panel', ticket: 'secret' }, 1000);
    upstream.emit('message', Buffer.from('OKlogin: '), true);
    const flush = await authenticated;

    flush(null);
    upstream.emit('message', Buffer.from('ignored'), true);

    assert.equal(upstream.listenerCount('message'), 0);
});
