<?php
// Prevent direct access
if (!defined('ACCESS')) {
    die('Direct access not permitted.');
}

// Validated env overrides for ports and encryption choices. The closures
// delegate to envPortOrDefault()/envChoiceOrDefault() (src/functions.php,
// loaded by index.php via the Composer autoloader) when available and fall
// back to a local implementation otherwise, so this file also loads
// standalone (without the autoloader) and stays functional if
// src/functions.php is reverted. Invalid overrides (non-numeric or
// out-of-range ports, values outside the allow-list) fall back to the
// documented defaults below instead of silently breaking transport.

/**
 * Reads a validated SMTP port env override, falling back to $defaultPort.
 *
 * @param string $envName     The environment variable to read.
 * @param int    $defaultPort Port used when the override is absent or invalid.
 * @return int The effective port number.
 */
$configEnvPort = static function (string $envName, int $defaultPort): int {
    if (function_exists('envPortOrDefault')) {
        return envPortOrDefault($envName, $defaultPort);
    }
    $value = getenv($envName);
    if ($value === false) {
        return $defaultPort;
    }
    $value = trim($value);
    if (!preg_match('/^[0-9]+$/', $value)) {
        return $defaultPort;
    }
    $port = (int)$value;
    return ($port >= 1 && $port <= 65535) ? $port : $defaultPort;
};

/**
 * Reads an allow-listed env override, falling back to $defaultValue.
 *
 * @param string       $envName        The environment variable to read.
 * @param list<string> $allowedValues  Lowercase values that may be selected.
 * @param string       $defaultValue   Value used when the override is absent or not allowed.
 * @return string The effective value.
 */
$configEnvChoice = static function (string $envName, array $allowedValues, string $defaultValue): string {
    if (function_exists('envChoiceOrDefault')) {
        return envChoiceOrDefault($envName, $allowedValues, $defaultValue);
    }
    $value = getenv($envName);
    if ($value === false) {
        return $defaultValue;
    }
    $value = strtolower(trim($value));
    return in_array($value, $allowedValues, true) ? $value : $defaultValue;
};

// Per-domain configuration.
//
// Each key is a bare host (and optional port) WITHOUT a scheme, e.g.
// 'example.com' or 'localhost:4321'. The active domain is resolved from the
// HTTP_ORIGIN header at runtime (see index.php + getDomainKeyFromOrigin()).
// There is deliberately NO 'default' fallback profile: an origin that does not
// match a configured domain is rejected with HTTP 403.
//
// A domain value is either a fully self-contained configuration array (including
// the mailer settings) or a string alias naming another domain key to reuse,
// e.g. 'www.a.com' => 'a.com'. Aliases avoid duplicating blocks and are
// resolved by resolveDomainConfig() (cycle-protected).
//
// Every per-domain block is fully self-contained, including the mailer
// settings. This allows each domain to use its own transport, e.g. domain A
// via Google XOAUTH2 (auth_type=oauth2) and domain B via SMTP basic auth
// (auth_type=password). Secrets MUST be injected via per-domain environment
// variables (see AGENTS.md §2); never hardcode them in this file.
//
// The redirect target is NOT part of the configuration: the form frontend MAY
// send a hidden '_next' field (e.g. the current page URL plus '?sent=true') to
// enable the legacy redirect mode. The value is strictly validated against the
// request origin before the user is redirected. If '_next' is missing, the
// request is handled as a pure POST/API request and answered with JSON
// (200 on success, 500 on failure) instead of a redirect.
return [
    'domains' => [
        // --- Example domain A: Google XOAUTH2 ---
        'a.com' => [
            'receiver_email' => getenv('A_COM_RECEIVER_EMAIL') ?: 'info@a.com',
            'email_subject' => getenv('A_COM_EMAIL_SUBJECT') ?: 'New message from contact form',
            'honeypot_value' => getenv('A_COM_HONEYPOT_VALUE') ?: '00000000-0000-0000-0000-000000000000',

            // Case-insensitive whitelist of allowed form fields.
            // 'email', 'message' and 'honeypot' are required. '_next' is OPTIONAL:
            // when present it enables the legacy redirect mode (same-origin
            // validated, see index.php); when absent the request is handled as a
            // pure POST/API request without a redirect.
            'whitelist' => ['email', 'name', 'message', 'phone', 'honeypot', 'subject', 'subject_prefix', '_next'],

            // Optional per-client sliding-window limit (abuse brake). Only
            // requests that pass validation (i.e. would actually send a mail)
            // are counted. 'client_ip_header' MUST name a header that the
            // reverse proxy overwrites (Caddy: X-Forwarded-For); set it to ''
            // only for a directly reachable app, which then trusts REMOTE_ADDR.
            // If the configured header is missing or not a valid IP, limiting
            // fails OPEN so a misconfigured proxy can never lock out all users.
            // Omit the key entirely to disable limiting. 'max' <= 0 disables it.
            'rate_limit' => [
                'max' => 10,
                'window' => 600,
                'client_ip_header' => 'X-Forwarded-For',
                // 'storage_dir' => '/var/cache/form2email-ratelimit',
            ],

            'mailer' => [
                'type' => 'phpmailer',
                'options' => [
                    'auth_type' => 'oauth2',

                    'host' => getenv('A_COM_SMTP_HOST') ?: 'smtp.gmail.com',
                    'port' => $configEnvPort('A_COM_SMTP_PORT', 587),
                    'encryption' => $configEnvChoice('A_COM_SMTP_ENCRYPTION', ['tls', 'ssl', 'none', 'plain'], 'tls'),
                    'username' => getenv('A_COM_SMTP_USERNAME') ?: 'info@a.com',
                    'from_email' => getenv('A_COM_FROM_EMAIL') ?: 'info@a.com',
                    'from_name' => getenv('A_COM_FROM_NAME') ?: 'Contact form - a.com',

                    // --- Used for 'oauth2' auth_type (with Google) ---
                    // Secrets MUST come from the environment; never hardcode them here.
                    'oauth' => [
                        'clientId' => getenv('A_COM_OAUTH_CLIENT_ID') ?: null,
                        'clientSecret' => getenv('A_COM_OAUTH_CLIENT_SECRET') ?: null,
                        'refreshToken' => getenv('A_COM_OAUTH_REFRESH_TOKEN') ?: null,
                    ],

                    // --- Used for 'password' auth_type (SMTP/Basic Auth) ---
                    'password' => getenv('A_COM_SMTP_PASSWORD') ?: null,
                ],
            ],
        ],

        // --- Example domain B: SMTP basic auth ---
        'b.com' => [
            'receiver_email' => getenv('B_COM_RECEIVER_EMAIL') ?: 'info@b.com',
            'email_subject' => getenv('B_COM_EMAIL_SUBJECT') ?: 'New message from contact form',
            'honeypot_value' => getenv('B_COM_HONEYPOT_VALUE') ?: '11111111-1111-1111-1111-111111111111',
            'whitelist' => ['email', 'name', 'message', 'phone', 'honeypot', 'subject', 'subject_prefix', '_next'],

            'mailer' => [
                'type' => 'phpmailer',
                'options' => [
                    'auth_type' => 'password',

                    'host' => getenv('B_COM_SMTP_HOST') ?: 'smtp.example.com',
                    'port' => $configEnvPort('B_COM_SMTP_PORT', 587),
                    'encryption' => $configEnvChoice('B_COM_SMTP_ENCRYPTION', ['tls', 'ssl', 'none', 'plain'], 'tls'),
                    'username' => getenv('B_COM_SMTP_USERNAME') ?: 'info@b.com',
                    'from_email' => getenv('B_COM_FROM_EMAIL') ?: 'info@b.com',
                    'from_name' => getenv('B_COM_FROM_NAME') ?: 'Contact form - b.com',

                    'oauth' => [
                        'clientId' => getenv('B_COM_OAUTH_CLIENT_ID') ?: null,
                        'clientSecret' => getenv('B_COM_OAUTH_CLIENT_SECRET') ?: null,
                        'refreshToken' => getenv('B_COM_OAUTH_REFRESH_TOKEN') ?: null,
                    ],

                    // --- Used for 'password' auth_type (SMTP/Basic Auth) ---
                    // Secrets MUST come from the environment; never hardcode them here.
                    'password' => getenv('B_COM_SMTP_PASSWORD') ?: null,
                ],
            ],
        ],

        // --- Aliases: several hosts sharing one domain block (no duplication) ---
        // 'www.a.com' routes to the same block as 'a.com'.
        'www.a.com' => 'a.com',
        // Local development profiles (e.g. Astro dev servers) reuse 'a.com'.
        'localhost:4321' => 'a.com',
        'localhost:4322' => 'a.com',
    ],
];
