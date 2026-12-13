<?php

declare(strict_types=1);

namespace Form2Email\Tests;

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Unit tests for the shared pure helpers declared in src/functions.php.
 *
 * These functions are the security-critical surface of the application
 * (whitelist enforcement, open-redirect mitigation, secret resolution) and
 * MUST be covered by automated tests to guard against regressions.
 */
final class FunctionsTest extends TestCase
{
    /**
     * Resets the shared environment state after each test so that env-based
     * assertions do not leak across tests.
     */
    protected function tearDown(): void
    {
        putenv('SMTP_PASSWORD');
        putenv('OAUTH_CLIENT_ID');
        putenv('OAUTH_CLIENT_SECRET');
        putenv('OAUTH_REFRESH_TOKEN');
        putenv('TEST_SMTP_PORT');
        putenv('TEST_SMTP_ENCRYPTION');
        parent::tearDown();
    }

    // ---------------------------------------------------------------------
    // areFieldsWhitelisted()
    // ---------------------------------------------------------------------

    public function test_areFieldsWhitelisted_returns_true_when_all_fields_allowed(): void
    {
        $fields    = ['email' => 'a@b.com', 'name' => 'John', 'message' => 'hi'];
        $whitelist = ['email', 'name', 'message'];

        $this->assertTrue(areFieldsWhitelisted($fields, $whitelist));
    }

    public function test_areFieldsWhitelisted_is_case_insensitive(): void
    {
        // The application normalises via strtolower(); ensure exact-match is
        // not required (defends against UI / HTML casing drift).
        $fields    = ['EMAIL' => 'a@b.com', 'Name' => 'John'];
        $whitelist = ['email', 'name'];

        $this->assertTrue(areFieldsWhitelisted($fields, $whitelist));
    }

    public function test_areFieldsWhitelisted_rejects_unknown_field(): void
    {
        // This is the whitelist bypass guard: an attacker-supplied extra key
        // (e.g., a forged submit button or hidden injection) MUST be rejected.
        $fields    = ['email' => 'a@b.com', 'role' => 'admin'];
        $whitelist = ['email', 'name', 'message'];

        $this->assertFalse(areFieldsWhitelisted($fields, $whitelist));
    }

    public function test_areFieldsWhitelisted_accepts_empty_input(): void
    {
        $this->assertTrue(areFieldsWhitelisted([], ['email', 'name']));
    }

    // ---------------------------------------------------------------------
    // getOriginFromUrl()
    // ---------------------------------------------------------------------

    /**
     * @return array<string, array{0:string, 1:string}>
     */
    #[DataProvider('provide_valid_origins')]
    public function test_getOriginFromUrl_normalises_valid_urls(string $url, string $expected): void
    {
        $this->assertSame($expected, getOriginFromUrl($url));
    }

    /** @return array<string, array{0:string, 1:string}> */
    public static function provide_valid_origins(): array
    {
        return [
            'plain https'              => ['https://example.com/thank-you', 'https://example.com'],
            'http with path and query' => ['http://example.com/path?x=1', 'http://example.com'],
            'uppercase host'           => ['https://EXAMPLE.COM/Path', 'https://example.com'],
            'explicit port'            => ['https://example.com:8443/x', 'https://example.com:8443'],
        ];
    }

    #[DataProvider('provide_open_redirect_attempts')]
    public function test_getOriginFromUrl_blocks_open_redirect_payloads(string $malicious): void
    {
        // Regression guard for the open-redirect class. None of these payloads
        // may produce an attacker-controlled origin.
        $this->assertSame('', getOriginFromUrl($malicious));
    }

    /** @return array<string, array{0:string}> */
    public static function provide_open_redirect_attempts(): array
    {
        return [
            'protocol-relative'  => ['//attacker.com/path'],
            'backslash bypass'   => ['https:\\\\attacker.com'],
            'javascript scheme'  => ['javascript://attacker.com/%0aalert(1)'],
            'data scheme'        => ['data:text/html,<script>alert(1)</script>'],
            'file scheme'        => ['file:///etc/passwd'],
            'missing host'       => ['https:///path-only'],
            'garbage'            => ['not-a-url'],
            'empty string'       => [''],
        ];
    }

    // ---------------------------------------------------------------------
    // getDomainKeyFromOrigin()
    // ---------------------------------------------------------------------

    /**
     * @return array<string, array{0:string, 1:string}>
     */
    #[DataProvider('provide_valid_origins_for_domain_key')]
    public function test_getDomainKeyFromOrigin_extracts_host(string $origin, string $expected): void
    {
        $this->assertSame($expected, getDomainKeyFromOrigin($origin));
    }

    /** @return array<string, array{0:string, 1:string}> */
    public static function provide_valid_origins_for_domain_key(): array
    {
        return [
            'plain https'             => ['https://reisinger.pictures', 'reisinger.pictures'],
            'http with port'          => ['http://localhost:4321', 'localhost:4321'],
            'uppercase host'          => ['HTTPS://EXAMPLE.COM/Path', 'example.com'],
            'with path and query'     => ['https://example.com/form?x=1', 'example.com'],
            'default https port'      => ['https://example.com:443/x', 'example.com'],
            'default http port'       => ['http://example.com:80/x', 'example.com'],
            'non-default port kept'   => ['https://example.com:8443/x', 'example.com:8443'],
            // Regression (found by tear): only the scheme's OWN default port
            // may be stripped; cross-default ports are non-standard and kept.
            'cross-default https port kept' => ['https://example.com:80/x', 'example.com:80'],
            'cross-default http port kept'  => ['http://example.com:443/x', 'example.com:443'],
        ];
    }

    #[DataProvider('provide_invalid_origins_for_domain_key')]
    public function test_getDomainKeyFromOrigin_rejects_invalid_input(string $invalid): void
    {
        $this->assertSame('', getDomainKeyFromOrigin($invalid));
    }

    /** @return array<string, array{0:string}> */
    public static function provide_invalid_origins_for_domain_key(): array
    {
        return [
            'empty string'       => [''],
            'protocol-relative'  => ['//attacker.com/path'],
            'backslash bypass'   => ['https:\\\\attacker.com'],
            'javascript scheme'  => ['javascript://attacker.com/%0aalert(1)'],
            'data scheme'        => ['data:text/html,<script>alert(1)</script>'],
            'file scheme'        => ['file:///etc/passwd'],
            'missing host'       => ['https:///path-only'],
            'garbage'            => ['not-a-url'],
        ];
    }

    // ---------------------------------------------------------------------
    // resolveDomainConfig()
    // ---------------------------------------------------------------------

    public function test_resolveDomainConfig_returns_config_for_direct_key(): void
    {
        $domains = [
            'a.com' => ['receiver_email' => 'info@a.com'],
            'b.com' => ['receiver_email' => 'info@b.com'],
        ];

        $this->assertSame(['receiver_email' => 'info@b.com'], resolveDomainConfig($domains, 'b.com'));
    }

    public function test_resolveDomainConfig_follows_single_alias(): void
    {
        $domains = [
            'reisinger.pictures' => ['receiver_email' => 'florian@reisinger.pictures'],
            'localhost:4321' => 'reisinger.pictures',
        ];

        $this->assertSame(
            ['receiver_email' => 'florian@reisinger.pictures'],
            resolveDomainConfig($domains, 'localhost:4321')
        );
    }

    public function test_resolveDomainConfig_follows_alias_chain(): void
    {
        $domains = [
            'a.com' => ['receiver_email' => 'info@a.com'],
            'b.com' => 'a.com',
            'c.com' => 'b.com',
        ];

        $this->assertSame(['receiver_email' => 'info@a.com'], resolveDomainConfig($domains, 'c.com'));
    }

    public function test_resolveDomainConfig_returns_null_for_unknown_key(): void
    {
        $this->assertNull(resolveDomainConfig(['a.com' => ['receiver_email' => 'x']], 'b.com'));
    }

    public function test_resolveDomainConfig_returns_null_for_empty_key(): void
    {
        $this->assertNull(resolveDomainConfig(['a.com' => ['receiver_email' => 'x']], ''));
    }

    public function test_resolveDomainConfig_returns_null_for_dangling_alias(): void
    {
        $domains = [
            'a.com' => 'does-not-exist.com',
        ];

        $this->assertNull(resolveDomainConfig($domains, 'a.com'));
    }

    public function test_resolveDomainConfig_returns_null_for_alias_cycle(): void
    {
        $domains = [
            'a.com' => 'b.com',
            'b.com' => 'a.com',
        ];

        $this->assertNull(resolveDomainConfig($domains, 'a.com'));
        $this->assertNull(resolveDomainConfig($domains, 'b.com'));
    }

    public function test_resolveDomainConfig_returns_null_for_non_array_leaf(): void
    {
        $domains = [
            'a.com' => 42,
        ];

        $this->assertNull(resolveDomainConfig($domains, 'a.com'));
    }

    // ---------------------------------------------------------------------
    // resolveMailerSecret()
    // ---------------------------------------------------------------------

    public function test_resolveMailerSecret_prefers_config_value(): void
    {
        // Config wins over env so local-dev overrides remain possible.
        putenv('SMTP_PASSWORD=env-should-be-ignored');
        $result = resolveMailerSecret(['password' => 'cfg-value'], 'password', 'SMTP_PASSWORD');

        $this->assertSame('cfg-value', $result);
    }

    public function test_resolveMailerSecret_falls_back_to_env(): void
    {
        // Production path: secrets live in env, config.php ships empty strings.
        putenv('SMTP_PASSWORD=env-secret-value');
        $result = resolveMailerSecret(['password' => ''], 'password', 'SMTP_PASSWORD');

        $this->assertSame('env-secret-value', $result);
    }

    public function test_resolveMailerSecret_returns_null_when_neither_source_provides_value(): void
    {
        // The application must be able to detect "no credential configured" and
        // trigger the failure webhook instead of silently sending with empty creds.
        putenv('SMTP_PASSWORD');
        $result = resolveMailerSecret(['password' => ''], 'password', 'SMTP_PASSWORD');

        $this->assertNull($result);
    }

    public function test_resolveMailerSecret_handles_missing_key(): void
    {
        putenv('OAUTH_CLIENT_ID=env-client-id');
        $result = resolveMailerSecret([], 'clientId', 'OAUTH_CLIENT_ID');

        $this->assertSame('env-client-id', $result);
    }

    // ---------------------------------------------------------------------
    // envPortOrDefault()
    // ---------------------------------------------------------------------

    public function test_envPortOrDefault_uses_valid_override(): void
    {
        putenv('TEST_SMTP_PORT=2525');

        $this->assertSame(2525, envPortOrDefault('TEST_SMTP_PORT', 587));
    }

    public function test_envPortOrDefault_trims_whitespace(): void
    {
        putenv('TEST_SMTP_PORT= 465 ');

        $this->assertSame(465, envPortOrDefault('TEST_SMTP_PORT', 587));
    }

    /** @return array<string, array{0:string}> */
    public static function provide_invalid_ports(): array
    {
        // Regression (found by tear): a plain (int) cast turned 'abc' into
        // port 0 and let out-of-range values through unchanged.
        return [
            'non-numeric'    => ['abc'],
            'out of range'   => ['99999'],
            'above max'      => ['65536'],
            'zero'           => ['0'],
            'negative'       => ['-1'],
            'decimal'        => ['587.9'],
            'empty'          => [''],
        ];
    }

    #[DataProvider('provide_invalid_ports')]
    public function test_envPortOrDefault_falls_back_on_invalid_override(string $raw): void
    {
        putenv('TEST_SMTP_PORT=' . $raw);

        $this->assertSame(587, envPortOrDefault('TEST_SMTP_PORT', 587));
    }

    public function test_envPortOrDefault_falls_back_when_unset(): void
    {
        putenv('TEST_SMTP_PORT');

        $this->assertSame(1025, envPortOrDefault('TEST_SMTP_PORT', 1025));
    }

    // ---------------------------------------------------------------------
    // envChoiceOrDefault()
    // ---------------------------------------------------------------------

    public function test_envChoiceOrDefault_uses_allowed_override_case_insensitively(): void
    {
        putenv('TEST_SMTP_ENCRYPTION=SSL');

        $this->assertSame('ssl', envChoiceOrDefault('TEST_SMTP_ENCRYPTION', ['tls', 'ssl', 'none', 'plain'], 'tls'));
    }

    /** @return array<string, array{0:string}> */
    public static function provide_invalid_choices(): array
    {
        // Regression (found by tear): an unlisted encryption value used to
        // pass through verbatim and be silently mapped by the mailer.
        return [
            'unknown value' => ['bogus'],
            'alias'         => ['starttls'],
            'empty'         => [''],
        ];
    }

    #[DataProvider('provide_invalid_choices')]
    public function test_envChoiceOrDefault_falls_back_on_unlisted_override(string $raw): void
    {
        putenv('TEST_SMTP_ENCRYPTION=' . $raw);

        $this->assertSame('tls', envChoiceOrDefault('TEST_SMTP_ENCRYPTION', ['tls', 'ssl', 'none', 'plain'], 'tls'));
    }

    public function test_envChoiceOrDefault_respects_the_allow_list(): void
    {
        putenv('TEST_SMTP_ENCRYPTION=none');

        $this->assertSame('tls', envChoiceOrDefault('TEST_SMTP_ENCRYPTION', ['tls', 'ssl'], 'tls'));
    }

    public function test_envChoiceOrDefault_falls_back_when_unset(): void
    {
        putenv('TEST_SMTP_ENCRYPTION');

        $this->assertSame('none', envChoiceOrDefault('TEST_SMTP_ENCRYPTION', ['tls', 'none'], 'none'));
    }

    // ---------------------------------------------------------------------
    // mailerContextSummary()
    // ---------------------------------------------------------------------

    public function test_mailerContextSummary_contains_transport_context(): void
    {
        $summary = mailerContextSummary(
            ['mailer_type' => 'phpmailer', 'receiver_email' => 'dest@example.com'],
            [
                'auth_type'  => 'password',
                'host'       => 'smtppro.zoho.eu',
                'port'       => 587,
                'encryption' => 'tls',
                'username'   => 'sender@example.com',
                'from_email' => 'sender@example.com',
                'password'   => 'super-secret',
            ]
        );

        $this->assertStringContainsString('mailer=phpmailer', $summary);
        $this->assertStringContainsString('host=smtppro.zoho.eu', $summary);
        $this->assertStringContainsString('port=587', $summary);
        $this->assertStringContainsString('encryption=tls', $summary);
        $this->assertStringContainsString('username=sender@example.com', $summary);
        $this->assertStringContainsString('receiver=dest@example.com', $summary);
    }

    public function test_mailerContextSummary_never_leaks_password(): void
    {
        // The log line must stay diagnosable without exposing credentials: only
        // allow-listed, non-secret fields may be serialised.
        $summary = mailerContextSummary(
            [],
            ['password' => 'super-secret', 'host' => 'smtp.example.com']
        );

        $this->assertStringNotContainsString('super-secret', $summary);
    }

    public function test_mailerContextSummary_renders_missing_values_as_dash(): void
    {
        $summary = mailerContextSummary([], []);

        $this->assertStringContainsString('host=-', $summary);
        $this->assertStringContainsString('username=-', $summary);
        $this->assertStringContainsString('receiver=-', $summary);
    }

    // ---------------------------------------------------------------------
    // mailerErrorHint()
    // ---------------------------------------------------------------------

    public function test_mailerErrorHint_detects_authentication_failure(): void
    {
        $hint = mailerErrorHint('SMTP Error: Could not authenticate.');

        $this->assertNotNull($hint);
        $this->assertStringContainsString('app-specific', $hint);
    }

    public function test_mailerErrorHint_detects_connection_failure(): void
    {
        $hint = mailerErrorHint('SMTP connect() failed. Connection refused');

        $this->assertNotNull($hint);
        $this->assertStringContainsString('host', $hint);
    }

    public function test_mailerErrorHint_returns_null_for_unknown_error(): void
    {
        $this->assertNull(mailerErrorHint('Some completely unknown transport error'));
    }
}
