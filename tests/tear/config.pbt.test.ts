/**
 * tear property tests for the real configuration files (config.php and
 * config.sample.php) and the secret/env resolution helper.
 *
 * The configs are loaded through the real PHP code (tests/tear/php-bridge.php
 * "loadConfig") under generated environment overrides, then resolved through
 * the real resolveDomainConfig(). The assertions state the contracts the
 * consumers rely on (index.php accesses honeypot_value / whitelist /
 * receiver_email / rate_limit / mailer unguarded, mailer_phpmailer.php
 * accesses host/port/encryption/auth_type/credentials), plus the documented
 * env-override semantics of AGENTS.md section 2: an empty or invalid
 * override must never silently replace the documented default, and secrets
 * must come from the environment only (never a hardcoded default).
 *
 * config.php is git-ignored and only exists in a deployed checkout, so it
 * is included in the scenarios only when present; config.sample.php (the
 * tracked template) always runs.
 */
import { expect } from "bun:test";
import { existsSync } from "node:fs";
import { gen, property } from "@anomaly/tear/pbt";
import { propTest } from "@anomaly/tear/pbt/bun";
import { callPhp } from "./php-bridge-client.ts";

type JsonObject = Record<string, unknown>;

// ---------------------------------------------------------------------------
// Config files under test and their environment variable universes
// ---------------------------------------------------------------------------

const CONFIG_FILES: Array<{ file: string; kind: "prod" | "sample" }> = [
  { file: "config.php", kind: "prod" },
  { file: "config.sample.php", kind: "sample" },
].filter((c) => existsSync(new URL(`../../${c.file}`, import.meta.url)));

const MAIL_SUFFIXES = [
  "RECEIVER_EMAIL",
  "EMAIL_SUBJECT",
  "HONEYPOT_VALUE",
  "SMTP_HOST",
  "SMTP_PORT",
  "SMTP_ENCRYPTION",
  "SMTP_USERNAME",
  "FROM_EMAIL",
  "FROM_NAME",
  "SMTP_PASSWORD",
];

function envNamesFor(file: string): string[] {
  if (file === "config.php") {
    return [
      ...MAIL_SUFFIXES.map((s) => `REISINGER_PICTURES_${s}`),
      ...MAIL_SUFFIXES.map((s) => `MAILPIT_${s}`),
      "APP_ENV",
    ];
  }
  return [
    ...MAIL_SUFFIXES.map((s) => `A_COM_${s}`),
    ...MAIL_SUFFIXES.map((s) => `B_COM_${s}`),
    "A_COM_OAUTH_CLIENT_ID",
    "A_COM_OAUTH_CLIENT_SECRET",
    "A_COM_OAUTH_REFRESH_TOKEN",
    "B_COM_OAUTH_CLIENT_ID",
    "B_COM_OAUTH_CLIENT_SECRET",
    "B_COM_OAUTH_REFRESH_TOKEN",
  ];
}

/** Every relevant variable unset (null), so each case starts from defaults. */
function clearedEnv(file: string): Record<string, string | null> {
  return Object.fromEntries(envNamesFor(file).map((name) => [name, null]));
}

async function loadConfig(
  file: string,
  env: Record<string, string | null>,
): Promise<{ domains: Record<string, JsonObject | string> }> {
  return (await callPhp("loadConfig", file, env)) as {
    domains: Record<string, JsonObject | string>;
  };
}

async function resolveDomain(
  domains: Record<string, unknown>,
  key: string,
): Promise<JsonObject | null> {
  return (await callPhp("resolveDomainConfig", domains, key)) as JsonObject | null;
}

function mailerOptions(cfg: JsonObject): JsonObject {
  const mailer = cfg.mailer as JsonObject;
  return mailer.options as JsonObject;
}

const EMAIL_RE = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;
const ENCRYPTIONS = ["tls", "ssl", "none", "plain"];
const EMPTYISH: unknown[] = [undefined, null, false, ""];

/** Contract for an SMTP port env override: valid decimal in 1..65535 wins. */
function expectedPort(raw: string, defaultPort: number): number {
  const trimmed = raw.trim();
  if (!/^[0-9]+$/.test(trimmed)) return defaultPort;
  const port = Number.parseInt(trimmed, 10);
  return port >= 1 && port <= 65535 ? port : defaultPort;
}

/** Contract for an encryption env override: allow-listed value wins. */
function expectedEncryption(raw: string, defaultEncryption: string): string {
  const normalized = raw.trim().toLowerCase();
  return ENCRYPTIONS.includes(normalized) ? normalized : defaultEncryption;
}

// ---------------------------------------------------------------------------
// Structural contract of both config files (env cleared, APP_ENV generated):
// bare lowercase domain keys, every entry resolvable, all fields the
// consumers read unguarded present and sane, secrets empty by default, and
// (config.php only) development profiles gated on APP_ENV=development.
// ---------------------------------------------------------------------------

const appEnvGen = gen.constantFrom("development", "production", "Production", "", "dev", "DEVELOPMENT");

propTest(
  "shipped configs are structurally sound",
  property(
    gen.tuple(
      gen.constantFrom(...CONFIG_FILES.map((c) => c.file)),
      appEnvGen,
    ),
    async ([file, appEnv], cx) => {
      const kind = CONFIG_FILES.find((c) => c.file === file)?.kind;
      const env = clearedEnv(file);
      if (file === "config.php") env.APP_ENV = appEnv;
      cx.collect(`${kind}:${appEnv === "development" ? "dev-env" : "non-dev-env"}`);

      const { domains } = await loadConfig(file, env);
      expect(Object.keys(domains).length, "config-domains-nonempty").toBeGreaterThan(0);

      for (const [key] of Object.entries(domains)) {
        expect(key === key.toLowerCase() && !key.includes("://") && !/[\s/\\]/.test(key),
          "config-key-bare-lowercase").toBe(true);
        expect(/^[a-z0-9.-]+(:[0-9]+)?$/.test(key), "config-key-format").toBe(true);
        const portPart = key.split(":")[1];
        if (portPart !== undefined) {
          const port = Number.parseInt(portPart, 10);
          expect(port >= 1 && port <= 65535, "config-key-port-range").toBe(true);
        }

        const cfg = await resolveDomain(domains, key);
        expect(cfg, "config-entry-resolves").not.toBeNull();
        if (cfg === null) continue;

        expect(EMAIL_RE.test(cfg.receiver_email as string), "config-receiver-email-valid").toBe(true);
        expect(typeof cfg.email_subject === "string" && cfg.email_subject !== "",
          "config-email-subject-nonempty").toBe(true);
        expect(typeof cfg.honeypot_value === "string" && cfg.honeypot_value !== "",
          "config-honeypot-nonempty").toBe(true);

        const whitelist = cfg.whitelist as string[];
        expect(Array.isArray(whitelist)
          && whitelist.every((f) => typeof f === "string" && f !== ""),
          "config-whitelist-entries").toBe(true);
        const lowered = whitelist.map((f) => f.toLowerCase());
        for (const required of ["email", "message", "honeypot"]) {
          expect(lowered.includes(required), "config-whitelist-required-fields").toBe(true);
        }

        const mailer = cfg.mailer as JsonObject;
        expect(["phpmailer", "native"].includes(mailer.type as string),
          "config-mailer-type").toBe(true);
        const options = mailerOptions(cfg);
        expect(["password", "oauth2"].includes(options.auth_type as string),
          "config-auth-type").toBe(true);
        expect(typeof options.host === "string" && options.host !== "",
          "config-smtp-host").toBe(true);
        expect(Number.isInteger(options.port)
          && (options.port as number) >= 1 && (options.port as number) <= 65535,
          "config-smtp-port-range").toBe(true);
        expect(ENCRYPTIONS.includes(options.encryption as string),
          "config-encryption-allowed").toBe(true);
        expect(EMAIL_RE.test(options.from_email as string), "config-from-email-valid").toBe(true);
        expect(typeof options.from_name === "string" && options.from_name !== "",
          "config-from-name").toBe(true);
        expect(typeof options.username === "string", "config-username-string").toBe(true);
        // Secrets have NO default anywhere (AGENTS.md section 2).
        expect(EMPTYISH.includes(options.password), "config-password-no-default").toBe(true);
        const oauth = options.oauth as JsonObject | undefined;
        if (oauth !== undefined) {
          for (const secret of [oauth.clientId, oauth.clientSecret, oauth.refreshToken]) {
            expect(EMPTYISH.includes(secret), "config-oauth-no-default").toBe(true);
          }
        }

        const rateLimit = cfg.rate_limit as JsonObject | undefined;
        if (rateLimit !== undefined) {
          const header = rateLimit.client_ip_header as string;
          expect(header === "" || /^[A-Za-z0-9-]+$/.test(header),
            "config-rate-limit-header").toBe(true);
          expect(header.toUpperCase() !== "REMOTE_ADDR",
            "config-rate-limit-header-not-remote-addr").toBe(true);
          if ((rateLimit.max as number) > 0) {
            expect((rateLimit.window as number) > 0, "config-rate-limit-window").toBe(true);
          }
        }
      }

      if (kind === "prod") {
        expect("reisinger.pictures" in domains, "config-prod-domain-present").toBe(true);
        const devKeys = ["mailpit.local", "localhost:4321", "localhost:4322"];
        expect(devKeys.every((k) => k in domains), "config-dev-gating").toBe(
          appEnv === "development",
        );
        if (appEnv === "development") {
          expect(await resolveDomain(domains, "localhost:4321"),
            "config-dev-alias-matches-prod").toEqual(
            await resolveDomain(domains, "reisinger.pictures"),
          );
        }
      } else {
        expect("a.com" in domains && "b.com" in domains,
          "config-sample-domains-present").toBe(true);
        expect(await resolveDomain(domains, "www.a.com"), "config-sample-www-alias").toEqual(
          await resolveDomain(domains, "a.com"),
        );
        expect(await resolveDomain(domains, "localhost:4321"),
          "config-sample-localhost-alias").toEqual(await resolveDomain(domains, "a.com"));
      }
    },
  ),
);

// ---------------------------------------------------------------------------
// Env override precedence (AGENTS.md section 2): a non-empty valid override
// wins over the config default; an empty override keeps the default; an
// INVALID port/encryption override must fall back to the default instead of
// silently producing a broken transport (port 0 / out-of-range, or an
// encryption mode the mailer maps to something the operator did not pick).
// Defaults are captured from the same file with all env vars cleared, so
// this property pins precedence, not the literal default values.
// ---------------------------------------------------------------------------

const domainChoices = [
  { file: "config.sample.php", domain: "a.com", prefix: "A_COM" },
  { file: "config.sample.php", domain: "b.com", prefix: "B_COM" },
  ...(CONFIG_FILES.some((c) => c.file === "config.php")
    ? [{ file: "config.php", domain: "reisinger.pictures", prefix: "REISINGER_PICTURES" }]
    : []),
];

const envOverrideGen = gen.record({
  receiver: gen.constantFrom("", "ops@example.net", "team+forms@example.org"),
  host: gen.constantFrom("", "smtp.example.net", "127.0.0.1", "mailpit.local"),
  username: gen.constantFrom("", "mailer@example.net"),
  from: gen.constantFrom("", "sender@example.net"),
  encryption: gen.constantFrom("", "tls", "ssl", "none", "plain", "TLS", "SSL", " tls ", "bogus", "starttls"),
  port: gen.constantFrom("", "587", "465", "1025", "2525", "abc", "0", "-1", "65536", "99999", "587.9", " 465 ", "0587"),
});

propTest(
  "config env overrides win when valid and fall back when invalid",
  property(
    gen.constantFrom(...domainChoices),
    envOverrideGen,
    async (choice, overrides, cx) => {
      const baseCfg = (await resolveDomain(
        (await loadConfig(choice.file, clearedEnv(choice.file))).domains,
        choice.domain,
      ))!;
      const baseline = mailerOptions(baseCfg);

      const env = clearedEnv(choice.file);
      env[`${choice.prefix}_RECEIVER_EMAIL`] = overrides.receiver;
      env[`${choice.prefix}_SMTP_HOST`] = overrides.host;
      env[`${choice.prefix}_SMTP_USERNAME`] = overrides.username;
      env[`${choice.prefix}_FROM_EMAIL`] = overrides.from;
      env[`${choice.prefix}_SMTP_ENCRYPTION`] = overrides.encryption;
      env[`${choice.prefix}_SMTP_PORT`] = overrides.port;
      cx.collect(
        expectedPort(overrides.port, -1) === -1 && overrides.port !== ""
          ? "port-invalid"
          : "port-valid-or-empty",
      );

      const cfg = (await resolveDomain(
        (await loadConfig(choice.file, env)).domains,
        choice.domain,
      ))!;
      const options = mailerOptions(cfg);

      expect(cfg.receiver_email, "config-env-receiver-email").toBe(
        overrides.receiver === "" ? baseCfg.receiver_email : overrides.receiver,
      );
      expect(options.host, "config-env-host").toBe(
        overrides.host === "" ? baseline.host : overrides.host,
      );
      expect(options.username, "config-env-username").toBe(
        overrides.username === "" ? baseline.username : overrides.username,
      );
      expect(options.from_email, "config-env-from-email").toBe(
        overrides.from === "" ? baseline.from_email : overrides.from,
      );
      expect(options.encryption, "config-env-encryption").toBe(
        expectedEncryption(overrides.encryption, baseline.encryption as string),
      );
      expect(options.port, "config-env-port").toBe(
        expectedPort(overrides.port, baseline.port as number),
      );
    },
  ),
);

// ---------------------------------------------------------------------------
// Secrets come from the environment only: a generated marker placed in the
// env must appear verbatim in the resolved config; with the env unset the
// secret must stay empty (no hardcoded fallback anywhere).
// ---------------------------------------------------------------------------

const secretScenarios = gen.constantFrom(
  { file: "config.sample.php", domain: "a.com", envName: "A_COM_SMTP_PASSWORD", secret: "password", appEnv: null },
  { file: "config.sample.php", domain: "a.com", envName: "A_COM_OAUTH_CLIENT_SECRET", secret: "clientSecret", appEnv: null },
  { file: "config.sample.php", domain: "b.com", envName: "B_COM_OAUTH_REFRESH_TOKEN", secret: "refreshToken", appEnv: null },
  ...(CONFIG_FILES.some((c) => c.file === "config.php")
    ? [
        { file: "config.php", domain: "reisinger.pictures", envName: "REISINGER_PICTURES_SMTP_PASSWORD", secret: "password", appEnv: null },
        { file: "config.php", domain: "mailpit.local", envName: "MAILPIT_SMTP_PASSWORD", secret: "password", appEnv: "development" },
      ]
    : []),
);

propTest(
  "config secrets come from the environment only",
  property(
    gen.tuple(
      secretScenarios,
      gen.bool(),
      gen.string({ minLength: 6, maxLength: 10, charset: "alphanumeric" }).map((s) => `s3cr3t-${s}`),
    ),
    async ([scenario, present, marker]) => {
      const env = clearedEnv(scenario.file);
      if (scenario.appEnv !== null) env.APP_ENV = scenario.appEnv;
      env[scenario.envName] = present ? marker : null;

      const cfg = (await resolveDomain(
        (await loadConfig(scenario.file, env)).domains,
        scenario.domain,
      ))!;
      const options = mailerOptions(cfg);
      const value = scenario.secret === "password"
        ? options.password
        : (options.oauth as JsonObject)[scenario.secret];

      if (present) {
        expect(value, "config-secret-from-env").toBe(marker);
      } else {
        expect(EMPTYISH.includes(value), "config-secret-no-default").toBe(true);
      }
    },
  ),
);

// ---------------------------------------------------------------------------
// resolveMailerSecret(): a non-empty config value wins over the env, an
// empty/missing/"0" config value falls back to the env, and no source at
// all resolves to null (so callers can fail fast on missing credentials).
// ---------------------------------------------------------------------------

propTest(
  "resolveMailerSecret prefers non-empty config then env then null",
  property(
    gen.tuple(
      gen.constantFrom("", "cfg-secret", "0", "another-cfg-value"),
      gen.bool(),
      gen.option(gen.constant("env-secret")),
    ),
    async ([configValue, keyPresent, envValue]) => {
      const configArray: JsonObject = keyPresent ? { password: configValue } : {};
      const result = await callPhp(
        "resolveMailerSecret",
        configArray,
        "password",
        "TEAR_SECRET_TEST",
        envValue,
      );
      const configUsable = keyPresent && configValue !== "" && configValue !== "0";
      expect(result, "secret-resolution-precedence").toBe(
        configUsable ? configValue : envValue,
      );
    },
  ),
);

// ---------------------------------------------------------------------------
// envPortOrDefault() / envChoiceOrDefault(): the env-resolution helpers the
// config files use for ports and encryption. Valid overrides win (ports
// trimmed, choices lowercased), everything else — unset, empty, garbage,
// out-of-range — falls back to the documented default. Before these
// helpers, a plain (int) cast turned SMTP_PORT=abc into port 0 and an
// out-of-range port passed through unchanged (see the token
// tpbt1_VFBCVAEAn3f0EqbRgbUHAAMAAAMAAAQAAAIAAAIAAAoABQ0ACgAAAQMAAQABBgQBBgMBAQMCAQMDAQMEAQMFAQMGAahRSWI).
// ---------------------------------------------------------------------------

const rawPortGen = gen.frequency([
  [3, gen.int({ min: -5, max: 70_000 }).map((n) => String(n))],
  [1, gen.constantFrom("", "abc", "587.9", " 465 ", "0587", "+587", "25x")],
  [1, gen.constantFrom(465, 587, 1025, 2525).map((n) => String(n))],
]);

propTest(
  "envPortOrDefault honours only in-range decimal ports",
  property(gen.option(rawPortGen), gen.int({ min: 1, max: 65535 }), async (raw, fallback, cx) => {
    const result = await callPhp("envPortOrDefault", "TEAR_PORT_TEST", fallback, raw);
    const expected = raw === null ? fallback : expectedPort(raw, fallback);
    cx.collect(raw !== null && expectedPort(raw, -1) !== -1 ? "port-accepted" : "port-fallback");
    expect(result, "env-port-resolution").toBe(expected);
  }),
);

const rawChoiceGen = gen.frequency([
  [3, gen.string({ minLength: 0, maxLength: 8, charset: "alphanumeric" })],
  [2, gen.constantFrom("", "tls", "ssl", "none", "plain", "TLS", "SSL", " tls ", "bogus", "starttls", "None")],
]);

propTest(
  "envChoiceOrDefault honours only allow-listed values",
  property(gen.option(rawChoiceGen), async (raw) => {
    const result = await callPhp(
      "envChoiceOrDefault",
      "TEAR_CHOICE_TEST",
      ["tls", "ssl", "none", "plain"],
      "tls",
      raw,
    );
    expect(result, "env-choice-resolution").toBe(
      raw === null ? "tls" : expectedEncryption(raw, "tls"),
    );
  }),
);
