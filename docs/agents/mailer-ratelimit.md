# Mailer failover and rate limiting — detail

Read this when changing `tests/MailpitMailerTest.php`, `mailer_phpmailer.php`, `mailer_native.php`,
`mailer.php`, the catch/exception flow in `index.php`, or `src/ratelimit.php`.
The invariants stay in `AGENTS.md`; this file holds the mechanics behind them.

## Failover validation after mailer changes

Any change to `mailer_phpmailer.php`, `mailer_native.php`, `mailer.php`, or the
catch/exception flow in `index.php` MUST be followed by a manual forced-failure
test (e.g. temporarily set an invalid `SMTP_PASSWORD` or stop the SMTP target).
The test MUST verify that a pure POST/API request (no `_next`) returns the JSON
`{"ok": false, "error": "Failed to send email."}` response with HTTP 500.

## Secret-free mailer logging

Mailer failure logs MUST carry the transport context (host, port, encryption,
auth type, username, sender, recipient) and an actionable hint, but MUST NEVER
contain the SMTP password or OAuth secrets. `mailerContextSummary()` MUST
serialise only an allow-list of non-secret fields and MUST stay covered by tests.

## Mailpit integration testing & email client compatibility

`tests/MailpitMailerTest.php` MUST keep sending real emails to a local Mailpit
instance (SMTP `127.0.0.1:1025`, UI/API `127.0.0.1:8025`, started via
`brew services start mailpit`); it MUST NOT delete messages from the shared
inbox and MUST skip when Mailpit is unreachable. Local/unencrypted SMTP
transports MUST use `encryption => 'none'` (STARTTLS-free, no AUTH).
`CharSet` MUST stay `'UTF-8'`. HTML bodies MUST convert newlines via `nl2br()`
and MUST NOT rely on the CSS `white-space` property.

## Rate limiting mechanics

- **Limit the send, not the request:** the per-domain limiter MUST run *after*
  input validation (whitelist + email check) so only requests that actually
  attempt to send a mail consume the quota.
- **Never collapse clients into one bucket:** the rate-limit key is
  `domain|client-ip`, where the IP MUST come from a header the trusted reverse
  proxy overwrites (Caddy: `X-Forwarded-For`). If that header is missing or not
  a valid IP, the limiter MUST fail OPEN. `client_ip_header => ''` (explicit
  direct mode, trusting `REMOTE_ADDR`) is only allowed when the app is
  reachable without a proxy.
- **Storage failures fail open:** the file-based counter (`src/ratelimit.php`)
  MUST allow the request on any storage or lock error.
- **Tests:** the window logic (`pruneTimestamps`, `isRateLimited`), the
  client-IP resolution (including its fail-open contract) and the storage layer
  MUST stay covered by `tests/RateLimitTest.php`. The end-to-end API path is
  covered by `tests/ApiSendEmailTest.php`.
