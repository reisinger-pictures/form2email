<?php
/**
 * NDJSON bridge between the tear property tests (TypeScript/Bun) and the real
 * PHP helpers in src/functions.php.
 *
 * tear has no native PHP adapter (only TypeScript, Rust and Swift), so the
 * generated inputs are produced in TypeScript and each case is evaluated by
 * calling the actual production function here — nothing is re-implemented.
 *
 * Protocol: one JSON object per line on stdin,
 *   {"fn": "<helper name>", "args": [<arg>, ...]}
 * and one JSON object per line on stdout,
 *   {"ok": true, "result": <return value>}   or   {"ok": false, "error": "..."}
 *
 * The process is long-lived: it reads lines until stdin reaches EOF, so the
 * per-case cost is a JSON round-trip instead of a fresh PHP interpreter.
 * Only an explicit allow-list of pure helpers may be dispatched.
 */

declare(strict_types=1);

// Keep PHP warnings off stdout so the NDJSON stream can never desync; they
// are still written to stderr via log_errors.
ini_set('display_errors', '0');

require_once __DIR__ . '/../../src/functions.php';

/**
 * Allow-listed pure helpers that the tear property tests may call.
 *
 * @var array<string, callable>
 */
$dispatch = [
    'areFieldsWhitelisted' => static fn (array $fields, array $whitelist): bool => areFieldsWhitelisted($fields, $whitelist),
    'getOriginFromUrl' => static fn (string $url): string => getOriginFromUrl($url),
    'getDomainKeyFromOrigin' => static fn (string $origin): string => getDomainKeyFromOrigin($origin),
    'resolveDomainConfig' => static fn (array $domains, string $domainKey): ?array => resolveDomainConfig($domains, $domainKey),
    'pruneTimestamps' => static fn (array $timestamps, int $now, int $window): array => pruneTimestamps($timestamps, $now, $window),
    'isRateLimited' => static fn (array $timestamps, int $max, int $now, int $window): bool => isRateLimited($timestamps, $max, $now, $window),
    'rateLimitClientIp' => static fn (array $server, string $header): ?string => rateLimitClientIp($server, $header),
    'mailerContextSummary' => static fn (array $config, array $mailerConfig): string => mailerContextSummary($config, $mailerConfig),
];

while (($line = fgets(STDIN)) !== false) {
    $line = trim($line);
    if ($line === '') {
        continue;
    }

    try {
        $request = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
        $fnName = (string)($request['fn'] ?? '');
        $args = $request['args'] ?? [];

        if (!isset($dispatch[$fnName]) || !is_array($args) || !array_is_list($args)) {
            throw new RuntimeException('Unknown or malformed bridge request.');
        }

        $result = $dispatch[$fnName](...$args);
        $response = ['ok' => true, 'result' => $result];
    } catch (Throwable) {
        // Generic message only: exception text can carry filesystem paths.
        $response = ['ok' => false, 'error' => 'Bridge request failed.'];
    }

    echo json_encode($response) . "\n";
    fflush(STDOUT);
}
