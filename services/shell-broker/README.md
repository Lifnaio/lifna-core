# Lifna shell broker

Tiny Node service that turns a one-time HMAC token from Laravel into a `docker exec -it` PTY pipe over a WebSocket.

## Why a separate process?

PHP can't keep a PTY-backed long-lived bidirectional stream cheaply. Node + `node-pty` is the well-trodden path used by VS Code, ttyd, Coder, and every PaaS web shell. Keeping it out of the Laravel app means:

- The PHP-FPM workers are not blocked by long-lived connections.
- The broker only needs the docker socket — it doesn't see the database, Stripe keys, or anything else in Laravel's environment.
- All authorisation lives in Laravel; the broker is a dumb pipe.

## Trust boundary

- The browser receives a one-time HMAC token from Laravel (after `SitePolicy::update` succeeds).
- The browser opens `wss://broker/?token=…` to the broker.
- The broker verifies the HMAC against `LIFNA_SHELL_TOKEN_SECRET` and the JTI's not-yet-used set.
- The container name is **inside the signed payload** — the broker never trusts client input for it. A compromised browser cannot pivot to another tenant's runtime.
- On disconnect the broker reads `~/.bash_history` from the container and POSTs it to Laravel, signed with `LIFNA_SHELL_WEBHOOK_SECRET`. Laravel runs `LogRedactor` over the body before persisting.

## One-off commands (Lifna CLI)

`lifna drush` / `lifna exec` ask Laravel for a token whose signed payload carries `cmd` (an argv array) and, for piped output, `tty: false`. The broker runs it as `bash --login -c 'exec "$@"' lifna <argv…>`, so the command is never re-parsed by a shell and `drush` is on `PATH`.

- `tty` absent: same PTY protocol as the browser shell. Every PTY session (browser too) now ends with `{"type":"exit","code":N}`.
- `tty: false`: no PTY. Client→broker binary frames are stdin and `{"type":"eof"}` closes it. Broker→client binary frames start with a channel byte (`1` stdout, `2` stderr); the last message is `{"type":"exit","code":N}`.

The `ended` webhook carries `exit_code` and no bash history; Laravel logged the (redacted) command when it minted the token.

## Environment

| Var | Purpose |
| --- | --- |
| `LIFNA_SHELL_TOKEN_SECRET` | Shared with Laravel. Verifies incoming tokens. |
| `LIFNA_SHELL_WEBHOOK_SECRET` | Shared with Laravel. Signs outgoing webhooks. |
| `LIFNA_SHELL_WEBHOOK_URL` | e.g. `https://lifna.io/webhooks/shell/event`. |
| `PORT` | Default `9223`. Front with Traefik on `wss://lifna.io/shell`. |
| `IDLE_TIMEOUT_SECONDS` | Default `900` (15 min). |
| `SHELL_USER` | Default `www-data`. Matches the existing provisioner permission model. |
| `DOCKER_BIN` | Default `docker`. |

## Production startup

Production startup uses `APP_HOST=app.lifna.io bash scripts/start-production-stack.sh shell-broker` from the application checkout. The script reads the mounted Docker socket's group ID, adds it as a supplementary group through a Compose override, and verifies `docker version` as the image's non-root `node` user. Both bootstrap and normal deployments use this path; keep the host socket's existing permissions.

## Run locally

```sh
cd services/shell-broker
npm install
LIFNA_SHELL_TOKEN_SECRET=dev \
LIFNA_SHELL_WEBHOOK_SECRET=dev \
LIFNA_SHELL_WEBHOOK_URL=http://host.docker.internal:8000/webhooks/shell/event \
node server.js
```

In Laravel `.env`:

```
LIFNA_SHELL_WS_URL=ws://localhost:9223
LIFNA_SHELL_TOKEN_SECRET=dev
LIFNA_SHELL_WEBHOOK_SECRET=dev
```

## Production

Mount the docker socket read-only **only if the host docker daemon is single-tenant** — anyone with socket access has root on the host. Better: run the broker in a sidecar with a docker-API proxy that restricts `exec` to containers matching `lifna-*`. This is a follow-up before going live.
