<?php
// Define constant to allow config access
define('ACCESS', true);
ini_set('display_errors', '0');

// Composer is optional for the native mailer. Its autoloader loads the
// shared helpers when installed; a dependency-free native install loads
// those same helpers directly. The PHPMailer dispatcher still checks for
// Composer when its transport is selected.
$autoloader = __DIR__ . '/vendor/autoload.php';
if (is_file($autoloader)) {
    require_once $autoloader;
} else {
    require_once __DIR__ . '/src/functions.php';
}

// Include configuration and mailer
$config = include('config.php');
require_once('mailer.php'); // Include the mailer dispatcher

// --- CORS & DOMAIN RESOLUTION ---
// Resolve the request origin against the per-domain configuration. There is
// deliberately NO fallback profile: an unknown origin is rejected with 403.
$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
$domainKey = getDomainKeyFromOrigin($origin);
$domainConfig = $domainKey === '' ? null : resolveDomainConfig($config['domains'], $domainKey);

if ($domainConfig === null) {
    http_response_code(403);
    exit('Forbidden: Unknown origin.');
}

header('Access-Control-Allow-Origin: ' . $origin);
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');

// Handle preflight requests gracefully
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // Validate honeypot field
    if (!isset($_POST['honeypot']) || $_POST['honeypot'] !== $domainConfig['honeypot_value']) {
        http_response_code(403);
        exit('Forbidden');
    }

    // Check if all fields are in the whitelist
    if (!areFieldsWhitelisted($_POST, $domainConfig['whitelist'])) {
        http_response_code(400);
        exit('Invalid form fields.');
    }

    // Validate mandatory email field
    if (empty($_POST['email']) || !filter_var($_POST['email'], FILTER_VALIDATE_EMAIL)) {
        http_response_code(400);
        exit('Invalid email address.');
    }

    $userEmail = $_POST['email'];

    // Build email message using only allowed fields
    $message = '';
    foreach ($_POST as $key => $value) {
        // Skip special fields and any fields with an empty value
        if ($key === 'honeypot' || $key === 'subject' || $key === 'subject_prefix' || $key === "_next" || trim((string)$value) === '') {
            continue;
        }
        $message .= ucfirst($key) . ":\n" . htmlspecialchars($value) . "\n\n";
    }

    // Prepare email subject
    $emailSubject = $domainConfig['email_subject'];

    if (!empty($_POST['subject'])) {
        $emailSubject = htmlspecialchars($_POST['subject']);
    }

    if (!empty($_POST['subject_prefix'])) {
        $emailSubject = '[' . htmlspecialchars($_POST['subject_prefix']) . '] ' . $emailSubject;
    }

    // --- REDIRECT TARGET (OPTIONAL, SAME-ORIGIN ONLY) ---
    // The request supports two modes:
    // 1. Legacy redirect mode: the frontend sends a hidden '_next' field
    //    pointing back to the form page (e.g. current URL plus '?sent=true').
    //    The value is strictly validated against the request origin; a missing
    //    or cross-origin target is rejected with 400.
    // 2. Pure POST/API mode: no '_next' field is sent. The request is treated
    //    as an API call and answered with a JSON response (200 on success,
    //    500 on failure) instead of a redirect.
    $isApiMode = false;
    $redirectUrl = null;

    if (empty($_POST['_next'])) {
        $isApiMode = true;
    } else {
        if (!filter_var($_POST['_next'], FILTER_VALIDATE_URL)) {
            http_response_code(400);
            exit('Invalid redirect target.');
        }

        $nextOrigin = getOriginFromUrl($_POST['_next']);
        $requestOrigin = getOriginFromUrl($origin);

        if (empty($nextOrigin) || $nextOrigin !== $requestOrigin) {
            http_response_code(400);
            exit('Invalid redirect target.');
        }

        $redirectUrl = $_POST['_next'];
    }

    // --- RATE LIMITING (OPTIONAL, PER DOMAIN) ---
    // The limit is applied AFTER validation on purpose: only requests that
    // would actually send a mail consume the quota. Counting raw requests here
    // (as a naive limiter would) lets bots that fail validation exhaust the
    // budget and lock out legitimate senders.
    //
    // Abuse prevention relies on this per-client limit plus the honeypot and
    // Origin allow-list (see AGENTS.md §7). Configured per domain via
    // 'rate_limit'; when the key is absent, no limiting happens.
    $rateLimit = $domainConfig['rate_limit'] ?? null;
    if (is_array($rateLimit) && (int)($rateLimit['max'] ?? 0) > 0) {
        require_once __DIR__ . '/src/ratelimit.php';

        $clientIp = rateLimitClientIp(
            $_SERVER,
            (string)($rateLimit['client_ip_header'] ?? 'X-Forwarded-For')
        );

        // Fail open when the client IP cannot be determined safely. Behind a
        // proxy, REMOTE_ADDR is the proxy's IP; using it as a fallback would
        // collapse every visitor into one shared bucket and lock out all users.
        if ($clientIp !== null) {
            $clientKey  = $domainKey . '|' . $clientIp;
            $storageDir = (string)($rateLimit['storage_dir'] ?? (sys_get_temp_dir() . '/form2email-ratelimit'));
            $window     = (int)($rateLimit['window'] ?? 300);

            if (!allowRequest($storageDir, $clientKey, (int)$rateLimit['max'], $window)) {
                error_log(sprintf(
                    'form2email rate limit exceeded: domain=%s client=%s',
                    $domainKey,
                    $clientIp
                ));

                http_response_code(429);
                header('Retry-After: ' . max(1, $window));

                if ($isApiMode) {
                    header('Content-Type: application/json');
                    echo json_encode(['ok' => false, 'error' => 'Too many requests.']);
                    exit;
                }

                exit('Too many requests.');
            }
        }
    }

    // --- PER-DOMAIN MAILER CONFIGURATION ---
    // The active domain block is fully self-contained, so its mailer type and
    // options (SMTP host, credentials, sender identity) replace the effective
    // configuration used by the mailer dispatcher.
    $config['receiver_email'] = $domainConfig['receiver_email'];
    $config['mailer_type'] = $domainConfig['mailer']['type'];
    $config['mailer_options'] = $domainConfig['mailer']['options'];

    // Send email using the new mailer function
    $mailError = null;
    $success = send_email(
        $config,
        $emailSubject,
        $message,
        $userEmail,
        $mailError
    );

    // --- RESPONSE HANDLING ---
    if ($success) {
        if ($isApiMode) {
            // Pure POST/API mode: respond with JSON instead of redirecting.
            header('Content-Type: application/json');
            echo json_encode(['ok' => true]);
        } else {
            // Legacy redirect mode: bounce back to the validated '_next' target.
            header("Location: " . $redirectUrl);
        }
        exit;
    }

    // Failure: the live app never calls external webhooks (see AGENTS.md §3).
    // The error is returned to the client as a JSON 500 response in API mode,
    // or as a plain-text 500 response in legacy redirect mode. Diagnostics come
    // from the structured, secret-free log line written by mailer_phpmailer.php.
    if ($isApiMode) {
        header('Content-Type: application/json');
        http_response_code(500);
        echo json_encode(['ok' => false, 'error' => 'Failed to send email.']);
        exit;
    }

    http_response_code(500);
    exit('Failed to send email.');
}

// Fallback for non-POST requests
http_response_code(405);
exit('Method not allowed.');