# AI Agent Guidelines (AGENTS.md)
Repository-specific rules for AI agents and developers. Rules only: decisions/rationale/history in `docs/decisions.md`, open work in GitHub Issues (`AGENTS.todo.md` is only a pointer). Read `docs/agents/mailer-ratelimit.md` when touching mailers, the `index.php` catch flow or `src/ratelimit.php`; `README.md` (→ "Redirect Target") for request modes; `deployment/DEPLOYMENT.md` for deploy/Compose. Commands from the repository root unless stated.

## 1. Agent Behavior & Documentation Strategy
* **Proactive Rule Suggestion:** if you identify a recurring issue, missing security best practice or structural improvement, proactively suggest a new rule here.
* **Language:** all code, comments and documentation (this file included) MUST be English; end-user text (e.g. chat) is German.
* **Complete Code Output:** when proposing changes or updating a file, ALWAYS output the complete file — never snippets, diffs or `// ... existing code ...` placeholders.
* **PHPDoc:** never remove or truncate existing PHPDoc; all methods/functions MUST have standard PHPDoc (description, `@param`, `@return`).

## 2. Environment & Security (Deployment)
* **Secrets:** never hardcode ANY sensitive data (including tokens, SMTP passwords, OAuth keys or webhook URLs) in code or `config.php`; read via `getenv('VARIABLE_NAME')`, injected through the host-only Compose `.env`. Compose environment values use `${VARIABLE_NAME}` interpolation; non-secret mail defaults are forwarded empty as `${VARIABLE_NAME:-}`. Update with `deployment/deploy.sh` (host `.env`: `/opt/stacks/form-reisinger-pictures/.env`).
* **Secret files never committed/synced:** `.env`/`.env.*` MUST be in `.gitignore` and excluded from `sync.sh`; production `.env` lives only on the host (0600) and the deploy script syncs only the Compose file, never creating/overwriting `.env`.
* **Single source of truth:** non-secret mail defaults (host, port, encryption, username, sender) live ONLY in `config.php`; `deployment/docker-compose.yml` forwards them empty (`${VARIABLE_NAME:-}`); duplicate defaults forbidden; secrets have NO default anywhere.

## 3. Architecture & Monitoring
* **Health checks never in the live app:** validating external connections (e.g. OAuth validity) MUST NEVER run in live web code; if needed, use a separate isolated sidecar in `deployment/docker-compose.yml` that must not block/mutate request handling.
* **Exactly two request modes** in `index.php` (see `README.md`): same-origin-validated redirect with `_next`, pure POST/API JSON without. No fallback; missing `_next` is deliberately NOT an error.
* **No external webhooks** (e.g. Make.com): NEVER forward form data or error payloads, including on successful sends. SMTP failures return directly — HTTP 500 JSON `{"ok": false, "error": "Failed to send email."}` in pure POST/API mode, HTTP 500 plain text in redirect mode; visibility via the secret-free `error_log` in `mailer_phpmailer.php` (detail: `docs/agents/mailer-ratelimit.md`).

## 4. Infrastructure as Code (IaC)
* `deployment/docker-compose.yml` MUST be version-controlled here and deployed with `deployment/deploy.sh` to `/opt/stacks/form-reisinger-pictures/compose.yaml`.

## 5. Test & Failover Discipline
* **Tests:** ALL security-critical or pure helper functions MUST have PHPUnit coverage in `tests/` (including whitelist, redirect-origin and secret/ENV helpers); new helpers MUST ship tests in the same change. `composer test` or `./vendor/bin/phpunit` MUST pass before merge.
* **Failover test:** any change to `mailer_phpmailer.php`/`mailer_native.php`/`mailer.php` or the `index.php` catch flow MUST be followed by a manual forced-failure test verifying the pure POST/API HTTP 500 JSON response. **Logging** must carry transport context + hint, NEVER password/OAuth secrets; `mailerContextSummary()` serialises only allow-listed non-secret fields and stays test-covered.
* **Mailpit:** `tests/MailpitMailerTest.php` sends real mail to local Mailpit (SMTP `127.0.0.1:1025`, UI `127.0.0.1:8025`, `brew services start mailpit`), MUST NOT delete from the shared inbox, MUST skip when unreachable; local transports use `encryption => 'none'`, `CharSet` stays `'UTF-8'`, HTML bodies use `nl2br()` (never CSS `white-space`). (Mechanics: `docs/agents/mailer-ratelimit.md`.)

## 6. Sync Workflow (Deployment)
On a requested code sync, REQUIRED order: 1. `composer test` or `./vendor/bin/phpunit` first — do not proceed if failing. 2. Commit and push reviewed changes. 3. Review `./sync.sh --dry-run`. 4. Only with explicit deployment authorization, `./sync.sh --apply`. The explicit runtime allowlist must not include server-local `config.php`, secrets, dependencies or tooling; never use a mirror/delete or blanket owner/mode change.

## 7. Rate Limiting & Abuse Prevention
* Limiter runs *after* validation (whitelist + email), keyed `domain|client-ip` from the proxy-overwritten header (Caddy `X-Forwarded-For`); missing/invalid IP or any storage/lock error in `src/ratelimit.php` → fail OPEN. `client_ip_header => ''` (direct `REMOTE_ADDR`) only when reachable without a proxy; never collapse clients into one bucket.
* Keep covered: window/IP/storage logic by `tests/RateLimitTest.php`, end-to-end API path by `tests/ApiSendEmailTest.php`.

## Gates
Rules at this level apply repo-wide; directory rules belong in that directory's `AGENTS.md` (loaded on reading its files). A plan in `docs/plans/` starts with `**Status:** Plan | In Progress | Done | Recommendation, not implemented`. Canonical rules enforced by `ratchet` (`agent-rules` preset, `.github/workflows/agent-gates.yml`): run `ratchet check` before every commit and in CI.
