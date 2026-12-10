/**
 * Authenticate the Proxmox termproxy stream before attaching the browser.
 * The first two response bytes are the acknowledgement, followed by raw PTY output.
 * Resolves with a function that stops buffering and sends what arrived meanwhile
 * to the browser's socket, or drops it when there is none (the browser left).
 */
export function authenticateTerminal(socket, { user, ticket }, timeoutMs) {
    return new Promise((resolve, reject) => {
        let prefix = Buffer.alloc(0);
        let authenticated = false;
        const pending = [];
        const timer = setTimeout(fail, timeoutMs);

        function cleanup() {
            clearTimeout(timer);
            socket.off('message', receive);
            socket.off('close', fail);
            socket.off('error', fail);
        }

        function fail() {
            cleanup();
            reject(new Error('Terminal authentication failed'));
        }

        function receive(data, isBinary) {
            if (!authenticated) {
                data = Buffer.concat([prefix, data]);
                if (data.length < 2) {
                    prefix = data;
                    return;
                }
                if (data[0] !== 79 || data[1] !== 75) {
                    fail();
                    return;
                }

                authenticated = true;
                clearTimeout(timer);
                socket.off('close', fail);
                socket.off('error', fail);
                data = data.subarray(2);
                resolve((client) => {
                    cleanup();
                    for (const [chunk, binary] of client ? pending : []) {
                        client.send(chunk, { binary });
                    }
                    pending.length = 0;
                });
            }

            if (data.length) {
                pending.push([data, isBinary]);
            }
        }

        socket.on('message', receive);
        socket.once('close', fail);
        socket.once('error', fail);
        socket.send(`${user}:${ticket}\n`, (error) => {
            if (error) fail();
        });
    });
}
