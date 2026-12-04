# Console proxy

Relays noVNC for VM consoles and xterm.js for admin LXC consoles. The panel authorizes sessions and issues single-use tickets. The proxy authenticates to Proxmox and relays the console stream. Proxmox credentials stay on the server. See [ADR 0002](../../docs/adr/0002-console-websocket-proxy.md).

For LXC, grant the panel's Proxmox token `VM.Audit` and `VM.Console` on the container and use a Proxmox release that supports API token authentication for `termproxy`. The panel checks the current console mode and accepts `tty` and `console`.

The separate LXC recovery console requires panel account confirmation and Shell console mode set by the Proxmox administrator. In Shell mode, Proxmox also grants a shell to users who have `VM.Console` on the container. Exit the recovery shell with `exit` before returning the container to its normal console mode.

## Configuration

| Variable | Default | Description |
|---|---|---|
| `PANEL_URL` | — (required) | Base URL the proxy uses to reach the panel, e.g. `http://nginx` |
| `CONSOLE_PROXY_SECRET` | — (required) | Same value as `CONSOLE_PROXY_SECRET` in the panel's `.env` |
| `HOST` | `0.0.0.0` | Listen address |
| `PORT` | `8090` | Listen port |

The web server must forward `/console-ws` with WebSocket upgrade headers to this service (see `deploy/docker/nginx.conf`). `GET /healthz` answers `ok`.

## Development

```bash
npm install
npm test
PANEL_URL=http://localhost:8000 CONSOLE_PROXY_SECRET=… npm start
```

Without Docker, set `CONSOLE_WEBSOCKET_URL=ws://localhost:8090/console-ws` in the panel's `.env` so browsers connect to the proxy directly.
