# Lifna CLI

Customers use the `lifna` command-line tool ([Lifnaio/lifna-cli](https://github.com/Lifnaio/lifna-cli), public) to open shells, run Drush, pull databases and files, and clone code. It talks to this app over HTTPS and to the shell broker over WSS. There is no SSH server.

## Server pieces

- `POST /api/cli/v1/auth/device` and `POST /api/cli/v1/auth/token` handle device-code sign-in. The person approves the code at `/cli/authorize` while logged in. Pending requests live in the cache for 10 minutes. The token is only created when the CLI collects it.
- CLI tokens are `LocalAccessToken`s with no site, abilities `read`, `shell` and `pull`, and a `LIFNA_CLI_TOKEN_TTL_DAYS` lifetime (90 days by default). People see and revoke them under Account settings → Command-line access. Site-scoped DDEV tokens never reach the CLI API.
- `cli.token` middleware (`AuthenticateCliToken`) signs the token's user in for the request, so `SitePolicy` applies as it does in the UI. Opening a shell or running a command requires `update`, the same as the browser shell.
- `ShellSessionStarter` is shared by the browser and the CLI: the same rate limits, the same Action and ShellSession. For `lifna drush` / `lifna exec`, the argv is signed into the broker token. The Action message shows it redacted. See `services/shell-broker/README.md` for the protocol.
- `db pull` / `files pull` use the existing DDEV pull API with the CLI token's `pull` ability.

## Compatibility

`GET /api/cli/v1/version` and `/me` return `LIFNA_CLI_MIN_VERSION`. Older CLIs print an upgrade warning. Raise it when an API change breaks older clients, and keep `/api/cli/v1` backwards compatible otherwise.

## Releasing the CLI

Push a `v*` tag in `Lifnaio/lifna-cli`. GoReleaser publishes the binaries and updates the Homebrew cask in `Lifnaio/homebrew-tap`, using the `HOMEBREW_TAP_TOKEN` secret.
