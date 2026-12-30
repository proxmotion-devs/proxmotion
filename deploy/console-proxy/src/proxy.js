import http from 'node:http';
import { WebSocket, WebSocketServer } from 'ws';
import { authenticateTerminal } from './terminal.js';

/** The panel issues tickets of 64 letters and digits (Str::random(64)). */
const TICKET = /^[A-Za-z0-9]{64}$/;

/**
 * The console proxy (docs/adr/0002-console-websocket-proxy.md).
 *
 * The browser connects to `<path>?ticket=…`. The ticket is redeemed at the
 * panel for the Proxmox vncwebsocket URLs and the API token header, then bytes
 * are relayed both ways. The proxy makes no access decisions itself: the panel
 * decides at redeem time and at every heartbeat.
 *
 * Never log tickets, VNC tickets or the authorization header.
 *
 * @param {{
 *   panel: { redeem(ticket: string): Promise<object|null>, heartbeat(session: string): Promise<boolean> },
 *   path?: string,
 *   heartbeatMs?: number,
 *   maxHeartbeatFailures?: number,
 *   upstreamTimeoutMs?: number,
 *   maxSessions?: number,
 *   maxBufferedBytes?: number,
 *   logger?: Pick<Console, 'info'|'warn'|'error'>,
 * }} options
 */
export function createConsoleProxy({
    panel,
    path = '/console-ws',
    heartbeatMs = 15_000,
    maxHeartbeatFailures = 3,
    upstreamTimeoutMs = 8_000,
    // Sessions open or being opened at once; more are refused with 503.
    maxSessions = 500,
    // Bytes queued for a peer that does not read: past this, the session is closed
    // instead of buffering without limit.
    maxBufferedBytes = 16 * 1024 * 1024,
    // Optional origin allowlist (empty = allow any origin, for backwards compatibility).
    allowedOrigins = [],
    // Interval for WebSocket ping/pong liveness checks (0 disables).
    pingMs = 30_000,
    logger = console,
}) {
    let sessions = 0;
    const allowedOriginSet = new Set(
        allowedOrigins.map((origin) => origin.trim().toLowerCase().replace(/\/+$/, '')).filter(Boolean),
    );

    const wss = new WebSocketServer({
        noServer: true,
        // VNC client messages are tiny; the clipboard is the largest.
        maxPayload: 256 * 1024,
        handleProtocols: (protocols) => (protocols.has('binary') ? 'binary' : false),
    });

    const server = http.createServer((request, response) => {
        if (request.url === '/healthz') {
            response.writeHead(200, { 'Content-Type': 'text/plain' }).end('ok');

            return;
        }

        response.writeHead(404).end();
    });

    server.on('upgrade', (request, socket, head) => {
        // A reset while the ticket is redeemed or Proxmox is reached would otherwise be an
        // unhandled 'error' event and end the whole process.
        socket.on('error', () => {});

        if (sessions >= maxSessions) {
            reject(socket, 503, 'Service Unavailable');

            return;
        }

        sessions++;
        let counted = true;
        const onPreAuthTimeout = () => reject(socket, 408, 'Request Timeout');
        const clearPreAuthTimeout = () => {
            socket.off('timeout', onPreAuthTimeout);
            socket.setTimeout(0);
        };
        const release = () => {
            clearPreAuthTimeout();
            if (counted) {
                counted = false;
                sessions--;
            }
        };
        socket.setTimeout(upstreamTimeoutMs);
        socket.once('timeout', onPreAuthTimeout);
        socket.once('close', release);

        handleUpgrade(request, socket, head, clearPreAuthTimeout).catch((error) => {
            clearPreAuthTimeout();
            logger.error(`console: upgrade failed: ${error.message}`);
            reject(socket, 500, 'Internal Server Error');
        });
    });

    async function handleUpgrade(request, socket, head, clearPreAuthTimeout) {
        const url = new URL(request.url ?? '/', 'http://localhost');
        const ticket = url.searchParams.get('ticket');

        if (url.pathname !== path || !ticket) {
            reject(socket, 404, 'Not Found');

            return;
        }

        if (
            request.method !== 'GET' ||
            (request.headers.upgrade ?? '').toLowerCase() !== 'websocket' ||
            !request.headers['sec-websocket-key'] ||
            request.headers['sec-websocket-version'] !== '13'
        ) {
            reject(socket, 400, 'Bad Request');

            return;
        }

        if (allowedOriginSet.size > 0) {
            const origin = (request.headers.origin ?? '').trim().toLowerCase();

            if (!origin || !allowedOriginSet.has(origin)) {
                reject(socket, 403, 'Forbidden');

                return;
            }
        }

        // Only something shaped like a panel ticket (64 letters and digits, ConsoleSessions)
        // is sent to the panel: guesses and junk never cost it a request.
        if (!TICKET.test(ticket)) {
            reject(socket, 401, 'Unauthorized');

            return;
        }

        // The browser already went away: never spend the ticket or open Proxmox for it.
        if (socket.destroyed) {
            return;
        }

        const connection = await panel.redeem(ticket);
        // The seconds left, counted from here: the panel corrects its time, this host's clock may be wrong.
        const expiresAt = !connection
            ? NaN
            : Number.isFinite(connection.expires_in)
              ? Date.now() + connection.expires_in * 1000
              : Date.parse(connection.expires_at);

        if (!connection || !(expiresAt > Date.now())) {
            reject(socket, 401, 'Unauthorized');

            return;
        }

        let clientClosed = false;
        const onEarlyClose = () => {
            clientClosed = true;
        };
        socket.once('close', onEarlyClose);

        let connected;

        // The ticket is redeemed: from here the browser waits as long as the hosts together may take.
        socket.setTimeout(upstreamTimeoutMs + 1_000);

        try {
            connected = await connectUpstream(connection.upstream, upstreamTimeoutMs);
        } catch (error) {
            socket.off('close', onEarlyClose);

            if (clientClosed || socket.destroyed) {
                return;
            }

            if (connection.upstream.terminal) {
                logger.warn(`console: server ${connection.server}: Proxmox terminal connection failed`);
                wss.handleUpgrade(request, socket, head, (client) => {
                    // An 'error' nobody listens to (a malformed frame while it
                    // closes) would end the proxy and every other session.
                    client.on('error', () => {});
                    closeQuietly(client, 4003, 'Terminal connection failed');
                });
                return;
            }

            logger.warn(`console: server ${connection.server}: Proxmox unreachable: ${error.message}`);
            reject(socket, 502, 'Bad Gateway');

            return;
        }

        socket.off('close', onEarlyClose);

        // Don't leave the Proxmox connection open if the browser went away meanwhile.
        const { upstream, flushTerminal } = connected;
        if (clientClosed || socket.destroyed) {
            // Stop buffering terminal output nobody will read.
            flushTerminal?.(null);
            closeQuietly(upstream, 1000, '');
            return;
        }
        socket.once('close', () => closeQuietly(upstream, 1000, ''));

        clearPreAuthTimeout();
        wss.handleUpgrade(request, socket, head, (client) => {
            relay(client, upstream, connection, expiresAt);
            flushTerminal?.(client);
        });
    }

    function relay(client, upstream, connection, expiresAt) {
        const { session, server: serverId } = connection;
        let closed = false;
        let heartbeatFailures = 0;

        logger.info(`console: server ${serverId}: session opened`);

        const close = (code, reason) => {
            if (closed) {
                return;
            }

            closed = true;
            clearTimeout(expiryTimer);
            clearInterval(heartbeatTimer);
            if (pingTimer) {
                clearInterval(pingTimer);
            }
            closeQuietly(client, code, reason);
            closeQuietly(upstream, 1000, '');
            logger.info(`console: server ${serverId}: session closed (${reason || code})`);
        };

        const expiryTimer = setTimeout(() => close(4000, 'Session expired'), Math.max(0, expiresAt - Date.now()));

        let alive = true;
        client.on('pong', () => {
            alive = true;
        });

        const pingTimer =
            pingMs > 0
                ? setInterval(() => {
                      if (!alive) {
                          client.terminate();
                          close(1001, 'Client timed out');

                          return;
                      }

                      alive = false;

                      try {
                          client.ping();
                      } catch {
                          close(1001, 'Client timed out');
                      }
                  }, pingMs)
                : null;

        const heartbeatTimer = setInterval(async () => {
            try {
                const active = await panel.heartbeat(session);
                heartbeatFailures = 0;

                if (!active) {
                    close(4001, 'Session ended');
                }
            } catch (error) {
                heartbeatFailures++;
                logger.warn(`console: server ${serverId}: heartbeat failed: ${error.message}`);

                // Fail closed when the panel stays unreachable.
                if (heartbeatFailures >= maxHeartbeatFailures) {
                    close(4002, 'Panel unreachable');
                }
            }
        }, heartbeatMs);

        client.on('message', (data, isBinary) => {
            if (upstream.readyState === WebSocket.OPEN) {
                if (upstream.bufferedAmount > maxBufferedBytes) {
                    close(1013, 'Console not reading');

                    return;
                }

                upstream.send(data, { binary: isBinary });
            }
        });
        upstream.on('message', (data, isBinary) => {
            if (client.readyState === WebSocket.OPEN) {
                // A browser that stops reading would make the proxy hold every screen update.
                if (client.bufferedAmount > maxBufferedBytes) {
                    close(1013, 'Client not reading');

                    return;
                }

                client.send(data, { binary: isBinary });
            }
        });

        client.on('close', () => close(1000, 'Client closed'));
        upstream.on('close', () => close(1000, 'Console closed'));
        client.on('error', () => close(1011, 'Client error'));
        upstream.on('error', () => close(1011, 'Console error'));
    }

    return {
        server,
        /** Close all sessions and stop listening. */
        async close() {
            for (const client of wss.clients) {
                closeQuietly(client, 1001, 'Proxy shutting down');
            }

            await new Promise((resolve) => {
                server.close(() => resolve());
                server.closeAllConnections?.();
            });
        },
    };
}

/**
 * Connect to the first vncwebsocket URL that answers (cluster host failover).
 * The hosts share `timeoutMs`: Proxmox waits only about ten seconds for the
 * connection, so a silent host must leave time for the next one.
 *
 * @param {{ urls: string[], authorization: string, verify_tls: boolean, terminal?: { user: string, ticket: string } }} upstream
 */
export async function connectUpstream(upstream, timeoutMs) {
    const errors = [];
    const urls = upstream.urls ?? [];
    const deadline = Date.now() + timeoutMs;

    for (const [index, url] of urls.entries()) {
        const share = Math.ceil((deadline - Date.now()) / (urls.length - index));

        try {
            return await openSocket(url, upstream, Math.max(1, share));
        } catch (error) {
            errors.push(error.message);
        }
    }

    throw new Error(errors.length > 0 ? errors.join('; ') : 'no upstream URLs');
}

function openSocket(url, upstream, timeoutMs) {
    const deadline = Date.now() + timeoutMs;

    return new Promise((resolve, reject) => {
        const socket = new WebSocket(url, ['binary'], {
            headers: { Authorization: upstream.authorization },
            rejectUnauthorized: upstream.verify_tls !== false,
            handshakeTimeout: timeoutMs,
            perMessageDeflate: false,
            // A full-screen raw framebuffer update stays well below this; ws's default is 100 MiB.
            maxPayload: 64 * 1024 * 1024,
        });

        const fail = (error) => {
            socket.removeAllListeners();
            socket.on('error', () => {});
            socket.terminate();
            // Error messages contain the host, never the query string or headers.
            reject(new Error(`${new URL(url).host}: ${error.message}`));
        };

        socket.once('open', async () => {
            socket.removeListener('error', fail);
            socket.removeListener('unexpected-response', unexpected);
            // relay() adds the real handler; until then an error must not crash the process.
            socket.on('error', () => {});
            try {
                const flushTerminal = upstream.terminal ? await authenticateTerminal(socket, upstream.terminal, Math.max(1, deadline - Date.now())) : null;
                if (socket.readyState !== WebSocket.OPEN) {
                    throw new Error('Upstream console closed');
                }
                resolve({ upstream: socket, flushTerminal });
            } catch (error) {
                fail(error);
            }
        });
        socket.once('error', fail);

        const unexpected = (_request, response) => fail(new Error(`HTTP ${response.statusCode}`));
        socket.once('unexpected-response', unexpected);
    });
}

function reject(socket, status, message) {
    if (socket.writable) {
        socket.write(`HTTP/1.1 ${status} ${message}\r\nConnection: close\r\nContent-Length: 0\r\n\r\n`);
    }

    socket.destroy();
}

function closeQuietly(socket, code, reason) {
    try {
        if (socket.readyState === WebSocket.OPEN || socket.readyState === WebSocket.CONNECTING) {
            socket.close(code, reason);
        }
    } catch {
        socket.terminate();
    }
}
