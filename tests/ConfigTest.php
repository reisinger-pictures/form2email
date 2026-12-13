<?php

declare(strict_types=1);

namespace Form2Email\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Unit tests for the shipped configuration files.
 *
 * These load the real config.sample.php (and config.php when present in a
 * deployed checkout; it is git-ignored) the same way index.php does, with
 * the relevant environment variables cleared first, and pin the structural
 * contract index.php and mailer_phpmailer.php rely on. The same invariants
 * are generated over many env combinations by the tear property tests in
 * tests/tear/config.pbt.test.ts; this suite lives in the default PHPUnit
 * run so CI pins them without Bun.
 */
final class ConfigTest extends TestCase
{
    /**
     * Environment values present before each test, for restoration.
     *
     * @var array<string, string|false>
     */
    private array $envSnapshot = [];

    /**
     * Snapshots and clears every environment variable the configs read, so
     * each test starts from the documented defaults regardless of the
     * developer/CI shell environment.
     */
    protected function setUp(): void
    {
        parent::setUp();

        if (!defined('ACCESS')) {
            define('ACCESS', true);
        }

        foreach ($this->configEnvNames() as $name) {
            $this->envSnapshot[$name] = getenv($name);
            putenv($name);
        }
    }

    /**
     * Restores the environment snapshot taken in setUp().
     */
    protected function tearDown(): void
    {
        foreach ($this->envSnapshot as $name => $value) {
            $value === false ? putenv($name) : putenv($name . '=' . $value);
        }
        $this->envSnapshot = [];

        parent::tearDown();
    }

    /**
     * All environment variables read by config.php / config.sample.php.
     *
     * @return list<string>
     */
    private function configEnvNames(): array
    {
        $suffixes = [
            'RECEIVER_EMAIL', 'EMAIL_SUBJECT', 'HONEYPOT_VALUE', 'SMTP_HOST',
            'SMTP_PORT', 'SMTP_ENCRYPTION', 'SMTP_USERNAME', 'FROM_EMAIL',
            'FROM_NAME', 'SMTP_PASSWORD',
        ];

        $names = ['APP_ENV'];
        foreach (['REISINGER_PICTURES', 'MAILPIT', 'A_COM', 'B_COM'] as $prefix) {
            foreach ($suffixes as $suffix) {
                $names[] = $prefix . '_' . $suffix;
            }
        }
        foreach (['A_COM', 'B_COM'] as $prefix) {
            foreach (['OAUTH_CLIENT_ID', 'OAUTH_CLIENT_SECRET', 'OAUTH_REFRESH_TOKEN'] as $suffix) {
                $names[] = $prefix . '_' . $suffix;
            }
        }

        return $names;
    }

    /**
     * Loads a shipped config file by basename from the repository root.
     *
     * @param string $file "config.php" or "config.sample.php".
     * @return array<string, mixed> The array returned by the config file.
     */
    private function loadConfig(string $file): array
    {
        $config = include dirname(__DIR__) . '/' . $file;
        $this->assertIsArray($config, $file . ' must return an array');

        return $config;
    }

    /**
     * Asserts the structural contract for one resolved domain entry.
     *
     * @param array<string, mixed> $domains The full 'domains' map.
     * @param string               $key     Domain key to resolve and check.
     */
    private function assertDomainConfigIsSound(array $domains, string $key): void
    {
        $this->assertMatchesRegularExpression(
            '/^[a-z0-9.-]+(:[0-9]+)?$/',
            $key,
            "Domain key '{$key}' must be a bare lowercase host[:port] without scheme"
        );

        $cfg = resolveDomainConfig($domains, $key);
        $this->assertNotNull($cfg, "Domain key '{$key}' must resolve to a config array");

        $this->assertNotFalse(
            filter_var($cfg['receiver_email'] ?? '', FILTER_VALIDATE_EMAIL),
            "Domain '{$key}' receiver_email must be a valid email address"
        );
        $this->assertNotEmpty($cfg['email_subject'] ?? null, "Domain '{$key}' needs an email_subject");
        $this->assertNotEmpty($cfg['honeypot_value'] ?? null, "Domain '{$key}' needs a honeypot_value");

        $whitelist = array_map('strtolower', $cfg['whitelist'] ?? []);
        foreach (['email', 'message', 'honeypot'] as $requiredField) {
            $this->assertContains(
                $requiredField,
                $whitelist,
                "Domain '{$key}' whitelist must contain required field '{$requiredField}'"
            );
        }

        $mailer = $cfg['mailer'] ?? [];
        $this->assertContains($mailer['type'] ?? null, ['phpmailer', 'native'], "Domain '{$key}' mailer type");
        $options = $mailer['options'] ?? [];
        $this->assertContains(
            $options['auth_type'] ?? null,
            ['password', 'oauth2'],
            "Domain '{$key}' auth_type"
        );
        $this->assertNotEmpty($options['host'] ?? null, "Domain '{$key}' needs an SMTP host");
        $this->assertIsInt($options['port'] ?? null, "Domain '{$key}' SMTP port must be an int");
        $this->assertGreaterThanOrEqual(1, $options['port'], "Domain '{$key}' SMTP port range");
        $this->assertLessThanOrEqual(65535, $options['port'], "Domain '{$key}' SMTP port range");
        $this->assertContains(
            $options['encryption'] ?? null,
            ['tls', 'ssl', 'none', 'plain'],
            "Domain '{$key}' encryption must be allow-listed"
        );
        $this->assertNotFalse(
            filter_var($options['from_email'] ?? '', FILTER_VALIDATE_EMAIL),
            "Domain '{$key}' from_email must be a valid email address"
        );
        $this->assertNotEmpty($options['from_name'] ?? null, "Domain '{$key}' needs a from_name");

        // Secrets have NO default anywhere (AGENTS.md section 2); with the
        // environment cleared they must stay empty.
        $this->assertEmpty(
            $options['password'] ?? null,
            "Domain '{$key}' must not ship a default SMTP password"
        );
        foreach (['clientId', 'clientSecret', 'refreshToken'] as $secretKey) {
            if (isset($options['oauth'][$secretKey])) {
                $this->assertEmpty(
                    $options['oauth'][$secretKey],
                    "Domain '{$key}' must not ship a default OAuth {$secretKey}"
                );
            }
        }

        $rateLimit = $cfg['rate_limit'] ?? null;
        if (is_array($rateLimit)) {
            $header = (string)($rateLimit['client_ip_header'] ?? '');
            $this->assertNotSame(
                'REMOTE_ADDR',
                strtoupper($header),
                "Domain '{$key}' rate_limit header must never be REMOTE_ADDR behind a proxy"
            );
            if ((int)($rateLimit['max'] ?? 0) > 0) {
                $this->assertGreaterThan(
                    0,
                    (int)($rateLimit['window'] ?? 0),
                    "Domain '{$key}' rate_limit needs a positive window when max > 0"
                );
            }
        }
    }

    /**
     * config.sample.php is structurally sound and its aliases share a.com.
     */
    public function test_sample_config_is_structurally_sound(): void
    {
        $domains = $this->loadConfig('config.sample.php')['domains'] ?? null;
        $this->assertIsArray($domains);
        $this->assertNotEmpty($domains);

        foreach (array_keys($domains) as $key) {
            $this->assertDomainConfigIsSound($domains, (string)$key);
        }

        $this->assertSame(
            resolveDomainConfig($domains, 'a.com'),
            resolveDomainConfig($domains, 'www.a.com'),
            'www.a.com must alias a.com'
        );
        $this->assertSame(
            resolveDomainConfig($domains, 'a.com'),
            resolveDomainConfig($domains, 'localhost:4321'),
            'localhost:4321 must alias a.com'
        );
    }

    /**
     * Invalid port/encryption overrides in config.sample.php fall back to
     * the defaults instead of breaking the transport (tear regression).
     */
    public function test_sample_config_env_overrides_fall_back_on_invalid_values(): void
    {
        putenv('A_COM_SMTP_PORT=abc');
        $config = $this->loadConfig('config.sample.php');
        $this->assertSame(587, $config['domains']['a.com']['mailer']['options']['port']);

        putenv('A_COM_SMTP_PORT=99999');
        $config = $this->loadConfig('config.sample.php');
        $this->assertSame(587, $config['domains']['a.com']['mailer']['options']['port']);

        putenv('A_COM_SMTP_PORT=2525');
        putenv('A_COM_SMTP_ENCRYPTION=bogus');
        $config = $this->loadConfig('config.sample.php');
        $this->assertSame(2525, $config['domains']['a.com']['mailer']['options']['port']);
        $this->assertSame('tls', $config['domains']['a.com']['mailer']['options']['encryption']);

        putenv('A_COM_SMTP_ENCRYPTION=SSL');
        putenv('A_COM_RECEIVER_EMAIL=ops@example.net');
        $config = $this->loadConfig('config.sample.php');
        $this->assertSame('ssl', $config['domains']['a.com']['mailer']['options']['encryption']);
        $this->assertSame('ops@example.net', $config['domains']['a.com']['receiver_email']);

        // An explicitly empty override keeps the documented default.
        putenv('A_COM_RECEIVER_EMAIL=');
        $config = $this->loadConfig('config.sample.php');
        $this->assertSame('info@a.com', $config['domains']['a.com']['receiver_email']);
    }

    /**
     * config.php (deployed checkouts only) is sound and gates its
     * development profiles on APP_ENV=development exactly.
     */
    public function test_config_php_is_structurally_sound_and_gates_dev_profiles(): void
    {
        $path = dirname(__DIR__) . '/config.php';
        if (!is_file($path)) {
            $this->markTestSkipped('config.php is git-ignored and only exists in a deployed checkout.');
        }

        // APP_ENV is cleared in setUp(): no dev profiles may leak into prod.
        $domains = $this->loadConfig('config.php')['domains'] ?? null;
        $this->assertIsArray($domains);
        $this->assertArrayHasKey('reisinger.pictures', $domains);
        $this->assertArrayNotHasKey('mailpit.local', $domains);
        $this->assertArrayNotHasKey('localhost:4321', $domains);

        foreach (array_keys($domains) as $key) {
            $this->assertDomainConfigIsSound($domains, (string)$key);
        }

        putenv('APP_ENV=development');
        $domains = $this->loadConfig('config.php')['domains'] ?? null;
        $this->assertIsArray($domains);
        $this->assertArrayHasKey('mailpit.local', $domains);
        $this->assertSame(
            resolveDomainConfig($domains, 'reisinger.pictures'),
            resolveDomainConfig($domains, 'localhost:4321'),
            'Dev aliases must reuse the production block'
        );

        foreach (array_keys($domains) as $key) {
            $this->assertDomainConfigIsSound($domains, (string)$key);
        }
    }

    /**
     * config.sample.php also loads standalone — in a fresh PHP process
     * without the Composer autoloader (hence without src/functions.php) —
     * and its local env-override fallback still validates invalid values.
     * This keeps a revert of src/functions.php from fatalling the config.
     */
    public function test_sample_config_loads_without_helpers_preloaded(): void
    {
        $code = 'define("ACCESS", true); putenv("A_COM_SMTP_PORT=abc");'
            . '$c = include ' . var_export(dirname(__DIR__) . '/config.sample.php', true) . ';'
            . 'echo $c["domains"]["a.com"]["mailer"]["options"]["port"];';

        $output = [];
        $exitCode = 0;
        exec(PHP_BINARY . ' -r ' . escapeshellarg($code) . ' 2>&1', $output, $exitCode);

        $this->assertSame(0, $exitCode, implode("\n", $output));
        $this->assertSame('587', trim(implode("\n", $output)));
    }

    /**
     * The Compose stack forwards every reisinger.pictures mail env var
     * (including FROM_EMAIL/FROM_NAME) empty, per AGENTS.md section 2, so
     * config.php stays the single source of the non-secret defaults.
     */
    public function test_compose_forwards_reisinger_mail_env_vars_empty(): void
    {
        $compose = file_get_contents(dirname(__DIR__) . '/deployment/docker-compose.yml');
        $this->assertNotFalse($compose);

        foreach (['SMTP_PASSWORD', 'SMTP_HOST', 'SMTP_PORT', 'SMTP_ENCRYPTION', 'SMTP_USERNAME', 'FROM_EMAIL', 'FROM_NAME'] as $suffix) {
            $name = 'REISINGER_PICTURES_' . $suffix;
            $this->assertStringContainsString(
                $name . '=${' . $name . ':-}',
                $compose,
                "docker-compose.yml must forward {$name} empty (:-)"
            );
        }
    }
}
