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
 * Only an explicit allow-list may be dispatched: pure helpers, plus
 * loadConfig as the sole non-pure dispatch (it executes a config include
 * under generated env overrides).
 *
 * The config properties additionally load the real config files
 * (config.php / config.sample.php) under generated environment overrides:
 * the env map is applied via putenv() for the duration of the include and
 * the previous process environment is restored afterwards, so cases can
 * never leak into each other.
 */

declare(strict_types=1);

// Keep PHP warnings off stdout so the NDJSON stream can never desync; they
// are still written to stderr via log_errors.
ini_set('display_errors', '0');

// The config files refuse direct access unless ACCESS is defined (index.php
// defines it before including them; the bridge does the same).
if (!defined('ACCESS')) {
    define('ACCESS', true);
}

require_once __DIR__ . '/../../src/functions.php';

/**
 * Runs a callback with the given environment overrides applied.
 *
 * Each key of $env is set via putenv() (null unsets it) for the duration of
 * the callback; the previous values (including "was not set") are
 * restored in a finally block so the long-lived bridge process never leaks
 * one property case into the next.
 *
 * @param array<string, string|null> $env      Environment overrides by name.
 * @param callable                   $callback Logic to run under the overrides.
 * @return mixed Whatever the callback returns.
 */
function tearBridgeWithEnv(array $env, callable $callback): mixed
{
    $previous = [];
    foreach ($env as $name => $value) {
        $previous[$name] = getenv((string)$name);
        $value === null ? putenv((string)$name) : putenv((string)$name . '=' . $value);
    }

    try {
        return $callback();
    } finally {
        foreach ($previous as $name => $value) {
            $value === false ? putenv((string)$name) : putenv((string)$name . '=' . $value);
        }
    }
}

/**
 * Loads a real config file (allow-listed) under generated env overrides.
 *
 * @param string                     $file Basename: "config.php" or "config.sample.php".
 * @param array<string, string|null> $env  Environment overrides by name (null unsets).
 * @return array The array returned by including the config file.
 */
function tearBridgeLoadConfig(string $file, array $env): array
{
    $paths = [
        'config.php' => __DIR__ . '/../../config.php',
        'config.sample.php' => __DIR__ . '/../../config.sample.php',
    ];

    if (!isset($paths[$file]) || !is_file($paths[$file])) {
        throw new RuntimeException('Unknown config file.');
    }

    return tearBridgeWithEnv($env, static function () use ($paths, $file): array {
        $config = include $paths[$file];
        if (!is_array($config)) {
            throw new RuntimeException('Config file did not return an array.');
        }
        return $config;
    });
}

/**
 * Allow-listed dispatches that the tear property tests may call: pure
 * helpers, plus `loadConfig` as the sole non-pure dispatch.
 *
 * @var array<string, callable>
 */
$dispatch = [
    'areFieldsWhitelisted' => static fn (array $fields, array $whitelist): bool => areFieldsWhitelisted($fields, $whitelist),
    'getOriginFromUrl' => static fn (string $url): string => getOriginFromUrl($url),
    'getDomainKeyFromOrigin' => static fn (string $origin): string => getDomainKeyFromOrigin($origin),
    'resolveDomainConfig' => static fn (array $domains, string $domainKey): ?array => resolveDomainConfig($domains, $domainKey),
    'resolveMailerSecret' => static function (array $configArray, string $configKey, string $envName, mixed $envValue): ?string {
        $env = [$envName => $envValue === null ? null : (string)$envValue];
        return tearBridgeWithEnv(
            $env,
            static fn (): ?string => resolveMailerSecret($configArray, $configKey, $envName)
        );
    },
    'envPortOrDefault' => static function (string $envName, int $defaultPort, mixed $envValue): int {
        $env = [$envName => $envValue === null ? null : (string)$envValue];
        return tearBridgeWithEnv(
            $env,
            static fn (): int => envPortOrDefault($envName, $defaultPort)
        );
    },
    'envChoiceOrDefault' => static function (string $envName, array $allowedValues, string $defaultValue, mixed $envValue): string {
        $env = [$envName => $envValue === null ? null : (string)$envValue];
        return tearBridgeWithEnv(
            $env,
            static fn (): string => envChoiceOrDefault($envName, $allowedValues, $defaultValue)
        );
    },
    'loadConfig' => static fn (string $file, array $env): array => tearBridgeLoadConfig($file, $env),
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
