/**
 * tear property tests for the pure helpers in src/functions.php.
 *
 * tear has no native PHP adapter, so inputs are generated here (Bun) and
 * evaluated by the real PHP code through tests/tear/php-bridge.php. The
 * assertions state the documented contracts of each helper (see the PHPDoc
 * in src/functions.php and AGENTS.md sections 5 and 7); they never
 * re-implement the helper under test.
 */
import { afterAll, expect, test } from "bun:test";
import { spawn, type ChildProcessWithoutNullStreams } from "node:child_process";
import { gen, property } from "@anomaly/tear/pbt";
import { createBunPropTest, propTest } from "@anomaly/tear/pbt/bun";

const NOW = 1_000_000;

// ---------------------------------------------------------------------------
// Persistent PHP bridge client (one process, NDJSON lines, serialised calls)
// ---------------------------------------------------------------------------

let bridge: ChildProcessWithoutNullStreams | null = null;
let buffer = "";
let waiters: Array<{ resolve: (line: string) => void; reject: (err: Error) => void }> = [];
let queue: Promise<unknown> = Promise.resolve();

function failAllWaiters(err: Error): void {
  const pending = waiters;
  waiters = [];
  for (const waiter of pending) waiter.reject(err);
}

function ensureBridge(): ChildProcessWithoutNullStreams {
  if (bridge) return bridge;
  bridge = spawn("php", [new URL("./php-bridge.php", import.meta.url).pathname], {
    stdio: ["pipe", "pipe", "pipe"],
  });
  bridge.stdout.setEncoding("utf8");
  bridge.stdout.on("data", (chunk: string) => {
    buffer += chunk;
    let idx: number;
    while ((idx = buffer.indexOf("\n")) >= 0) {
      const line = buffer.slice(0, idx);
      buffer = buffer.slice(idx + 1);
      waiters.shift()?.resolve(line);
    }
  });
  bridge.stderr.on("data", (chunk: Buffer) => process.stderr.write(chunk));
  // A dead bridge must fail fast instead of hanging every pending call.
  const onDead = (err: Error) => {
    failAllWaiters(err);
    bridge = null;
  };
  bridge.on("error", onDead);
  bridge.on("exit", (code) => onDead(new Error(`php-bridge exited with code ${code}`)));
  return bridge;
}

async function callPhp(fn: string, ...args: unknown[]): Promise<unknown> {
  const proc = ensureBridge();
  const task = queue.then(async () => {
    const linePromise = new Promise<string>((resolve, reject) => {
      const waiter = { resolve, reject };
      waiters.push(waiter);
      setTimeout(() => {
        waiters = waiters.filter((w) => w !== waiter);
        reject(new Error(`php-bridge ${fn} timed out after 10s`));
      }, 10_000).unref?.();
    });
    proc.stdin.write(JSON.stringify({ fn, args }) + "\n");
    const parsed = JSON.parse(await linePromise) as
      | { ok: true; result: unknown }
      | { ok: false; error: string };
    if (!parsed.ok) throw new Error(`php-bridge ${fn} failed: ${parsed.error}`);
    return parsed.result;
  });
  queue = task.catch(() => undefined);
  return task;
}

afterAll(() => {
  bridge?.kill();
  bridge = null;
});

// ---------------------------------------------------------------------------
// Shared generators (small ranges so boundaries and collisions occur often)
// ---------------------------------------------------------------------------

// Mostly integer offsets around NOW; occasionally a non-integer entry, which
// pruneTimestamps must discard defensively (corrupted counter file).
const timestampEntries = gen.array(
  gen.frequency([
    [8, gen.int({ min: -6, max: 2 }).map((offset) => NOW + offset)],
    [1, gen.constant("not-an-int" as const)],
    [1, gen.constant(12.5)],
  ]),
  { minLength: 0, maxLength: 8 },
);
const timestampsOf = timestampEntries;
const windowGen = gen.int({ min: -2, max: 6 });

function count<T>(xs: readonly T[], value: T): number {
  return xs.filter((x) => x === value).length;
}

// ---------------------------------------------------------------------------
// pruneTimestamps(): every output stays inside (now-window, now], in-window
// multiplicities are preserved exactly, and pruning is idempotent.
// ---------------------------------------------------------------------------

propTest(
  "pruneTimestamps keeps exactly the in-window timestamps",
  property(timestampsOf, windowGen, async (timestamps, window, cx) => {
    const pruned = (await callPhp("pruneTimestamps", timestamps, NOW, window)) as number[];
    cx.collect(window <= 0 ? "window-non-positive" : "window-positive");
    cx.collect(timestamps.includes(NOW - window) ? "boundary-hit" : "no-boundary");

    for (const t of pruned) {
      expect(t > NOW - window && t <= NOW, "pruneTimestamps-inside-window").toBe(true);
    }
    for (const t of new Set(timestamps)) {
      if (t > NOW - window && t <= NOW) {
        expect(count(pruned, t), "pruneTimestamps-preserves-multiplicity").toBe(count(timestamps, t));
      } else {
        expect(count(pruned, t), "pruneTimestamps-drops-outside").toBe(0);
      }
    }

    const repruned = (await callPhp("pruneTimestamps", pruned, NOW, window)) as number[];
    expect(repruned, "pruneTimestamps-idempotent").toEqual(pruned);
  }),
);

// ---------------------------------------------------------------------------
// isRateLimited() must agree with pruneTimestamps(): limited exactly when
// the in-window count reaches a positive max inside a positive window.
// ---------------------------------------------------------------------------

propTest(
  "isRateLimited agrees with pruneTimestamps",
  property(
    timestampsOf,
    gen.int({ min: -1, max: 4 }),
    windowGen,
    async (timestamps, max, window, cx) => {
      const pruned = (await callPhp("pruneTimestamps", timestamps, NOW, window)) as number[];
      const limited = await callPhp("isRateLimited", timestamps, max, NOW, window);
      cx.collect(max <= 0 ? "max-disabled" : "max-positive");
      expect(limited, "isRateLimited-matches-pruned-count").toBe(
        max > 0 && window > 0 && pruned.length >= max,
      );
    },
  ),
);

// ---------------------------------------------------------------------------
// areFieldsWhitelisted(): true exactly when every field key (lowercased) is
// in the whitelist; field casing must not matter.
// ---------------------------------------------------------------------------

const fieldKeys = gen.array(
  gen.constantFrom("email", "EMAIL", "Name", "message", "_next", "role", "token"),
  { minLength: 0, maxLength: 5 },
);
const fieldsGen = fieldKeys.map((keys) =>
  Object.fromEntries(keys.map((key) => [key, "x"])),
);
const whitelistGen = gen
  .array(gen.constantFrom("email", "EMAIL", "name", "Name", "message", "_next", "role"), {
    minLength: 0,
    maxLength: 5,
  })
  .map((keys) => [...new Set(keys)]);

propTest(
  "areFieldsWhitelisted accepts exactly the whitelisted keys",
  property(fieldsGen, whitelistGen, async (fields, whitelist) => {
    const result = await callPhp("areFieldsWhitelisted", fields, whitelist);
    const lowered = whitelist.map((key) => key.toLowerCase());
    const expected = Object.keys(fields).every((key) => lowered.includes(key.toLowerCase()));
    expect(result, "whitelist-membership").toBe(expected);
  }),
);

// ---------------------------------------------------------------------------
// getOriginFromUrl() / getDomainKeyFromOrigin(): normalisation, the
// round-trip between the two, default-port stripping and case invariance.
// ---------------------------------------------------------------------------

const urlPartsGen = gen.record({
  scheme: gen.constantFrom("http", "https", "HTTP", "HTTPS"),
  host: gen.constantFrom("example.com", "EXAMPLE.COM", "localhost", "sub.example.co.uk"),
  port: gen.option(gen.constantFrom(80, 443, 8080, 8443)),
  path: gen.constantFrom("", "/thank-you", "/a/b?x=1#frag"),
});

propTest(
  "origin and domain-key helpers round-trip valid URLs",
  property(urlPartsGen, async (parts, cx) => {
    const url = `${parts.scheme}://${parts.host}${parts.port ? `:${parts.port}` : ""}${parts.path}`;
    const origin = (await callPhp("getOriginFromUrl", url)) as string;
    expect(origin, "origin-not-rejected").not.toBe("");

    const exactOrigin = `${parts.scheme.toLowerCase()}://${parts.host.toLowerCase()}${parts.port ? `:${parts.port}` : ""}`;
    expect(origin, "origin-normalised").toBe(exactOrigin);

    const keyFromUrl = await callPhp("getDomainKeyFromOrigin", url);
    const keyFromOrigin = await callPhp("getDomainKeyFromOrigin", origin);
    expect(keyFromOrigin, "domain-key-round-trip").toBe(keyFromUrl);

    const scheme = parts.scheme.toLowerCase();
    const isDefaultPort =
      (scheme === "http" && parts.port === 80) || (scheme === "https" && parts.port === 443);
    const isCrossDefaultPort =
      (scheme === "http" && parts.port === 443) || (scheme === "https" && parts.port === 80);
    cx.collect(isCrossDefaultPort ? "cross-default-port" : "scheme-matching-port");
    // The cross-default expectation lives in the isolated known-bug property
    // below, so a failure there can never mask the assertions in this one.
    if (!isCrossDefaultPort) {
      const expectedKey =
        parts.port && !isDefaultPort
          ? `${parts.host.toLowerCase()}:${parts.port}`
          : parts.host.toLowerCase();
      expect(keyFromUrl, "domain-key-default-port-stripped").toBe(expectedKey);
    }

    const upperUrl = `${parts.scheme.toUpperCase()}://${parts.host.toUpperCase()}${parts.port ? `:${parts.port}` : ""}${parts.path}`;
    expect(await callPhp("getOriginFromUrl", upperUrl), "origin-case-invariant").toBe(origin);
    expect(await callPhp("getDomainKeyFromOrigin", upperUrl), "domain-key-case-invariant").toBe(
      keyFromUrl,
    );
  }),
);

// KNOWN BUG (found by tear, replay token
// tpbt1_VFBCVAEAQKtyymqmRQ4FAAQAAAQAAQIAAQQAAAMABwAABQQABQMAAQMBAQMCAgMDAQMEAYOGOJY):
// getDomainKeyFromOrigin() strips both ports 80 and 443 regardless of scheme,
// so http://example.com:443 and https://example.com:80 both lose their port
// although only scheme-matching default ports should be stripped. Isolated
// here so it cannot mask the property above. Fix src/functions.php to strip
// only the scheme's own default port, then convert this back to a plain
// propTest (it turns red the day the bug is fixed).
const propTestKnownBug = createBunPropTest(test.failing);

const crossDefaultPartsGen = gen
  .tuple(
    gen.constantFrom("http", "https"),
    gen.constantFrom("example.com", "EXAMPLE.COM", "localhost", "sub.example.co.uk"),
  )
  .map(([scheme, host]) => ({ scheme, host, port: scheme === "http" ? 443 : 80 }));

propTestKnownBug(
  "getDomainKeyFromOrigin keeps cross-default ports",
  { failureDir: "none" },
  property(crossDefaultPartsGen, async (parts) => {
    const url = `${parts.scheme}://${parts.host}:${parts.port}`;
    const key = await callPhp("getDomainKeyFromOrigin", url);
    expect(key, "domain-key-cross-default-port-kept").toBe(
      `${parts.host.toLowerCase()}:${parts.port}`,
    );
  }),
);

const rejectedUrls = gen.constantFrom(
  "javascript://attacker.example/alert(1)",
  "data:text/html,<script>alert(1)</script>",
  "file:///etc/passwd",
  "ftp://attacker.example/x",
  "//attacker.example/path",
  "https:\\\\attacker.example",
  "https:///path-only",
  "not-a-url",
  "",
);

propTest(
  "origin helpers reject open-redirect payloads",
  property(rejectedUrls, async (url) => {
    expect(await callPhp("getOriginFromUrl", url), "origin-rejects-payload").toBe("");
    expect(await callPhp("getDomainKeyFromOrigin", url), "domain-key-rejects-payload").toBe("");
  }),
);

// ---------------------------------------------------------------------------
// resolveDomainConfig(): direct configs, alias chains, and all unresolvable
// shapes (cycle, self-alias, dangling, empty alias, non-array leaf or chain
// ending in one, unknown or empty key).
// ---------------------------------------------------------------------------

const domainScenarioGen = gen
  .constantFrom(
    "direct",
    "alias",
    "chain",
    "cycle",
    "self",
    "dangling",
    "nonarray",
    "alias-to-nonarray",
    "empty-alias",
    "unknown",
    "empty-key",
  )
  .map((kind) => {
    const cfgA = { receiver_email: "info@a.example" };
    const a = "a.example";
    const b = "b.example";
    const c = "c.example";
    switch (kind) {
      case "direct":
        return { domains: { [a]: cfgA }, key: a, expected: cfgA };
      case "alias":
        return { domains: { [a]: cfgA, [b]: a }, key: b, expected: cfgA };
      case "chain":
        return { domains: { [a]: cfgA, [b]: a, [c]: b }, key: c, expected: cfgA };
      case "cycle":
        return { domains: { [a]: b, [b]: a }, key: a, expected: null };
      case "self":
        return { domains: { [a]: a }, key: a, expected: null };
      case "dangling":
        return { domains: { [a]: "missing.example" }, key: a, expected: null };
      case "nonarray":
        return { domains: { [a]: 42 }, key: a, expected: null };
      case "alias-to-nonarray":
        return { domains: { [a]: b, [b]: 42 }, key: a, expected: null };
      case "empty-alias":
        return { domains: { [a]: "" }, key: a, expected: null };
      case "empty-key":
        return { domains: { [a]: cfgA }, key: "", expected: null };
      default:
        return { domains: { [a]: cfgA }, key: "missing.example", expected: null };
    }
  });

propTest(
  "resolveDomainConfig follows aliases and rejects unresolvable shapes",
  property(domainScenarioGen, async (scenario, cx) => {
    cx.collect(scenario.expected === null ? "unresolvable" : "resolvable");
    const result = await callPhp("resolveDomainConfig", scenario.domains, scenario.key);
    expect(result, "resolve-domain-config").toEqual(scenario.expected);
  }),
);

// ---------------------------------------------------------------------------
// rateLimitClientIp(): proxy mode trusts only the configured header (first
// chain entry) and fails closed to null — never to REMOTE_ADDR; direct mode
// (empty header) uses a valid REMOTE_ADDR only.
// ---------------------------------------------------------------------------

const ipScenarioGen = gen
  .tuple(
    gen.constantFrom(
      "proxy-first",
      "proxy-custom-header",
      "proxy-missing",
      "proxy-invalid",
      "proxy-first-invalid",
      "proxy-remote-addr-header",
      "direct-valid",
      "direct-invalid",
    ),
    gen.array(gen.constantFrom("203.0.113.7", "198.51.100.9", "192.0.2.44", "2001:db8::1"), {
      minLength: 1,
      maxLength: 3,
    }),
  )
  .map(([kind, ips]) => {
    const proxy = "172.18.0.3";
    switch (kind) {
      case "proxy-first":
        return {
          server: { HTTP_X_FORWARDED_FOR: ips.join(", "), REMOTE_ADDR: proxy },
          header: "X-Forwarded-For",
          expected: ips[0],
        };
      case "proxy-custom-header":
        return {
          server: { HTTP_X_REAL_IP: ips[0], REMOTE_ADDR: proxy },
          header: "X-Real-IP",
          expected: ips[0],
        };
      case "proxy-missing":
        return { server: { REMOTE_ADDR: proxy }, header: "X-Forwarded-For", expected: null };
      case "proxy-invalid":
        return {
          server: { HTTP_X_FORWARDED_FOR: "not-an-ip", REMOTE_ADDR: proxy },
          header: "X-Forwarded-For",
          expected: null,
        };
      case "proxy-first-invalid":
        // Only the FIRST chain entry counts: an invalid first entry must
        // yield null even when a later entry would be a valid IP.
        return {
          server: { HTTP_X_FORWARDED_FOR: ["not-an-ip", ...ips].join(", "), REMOTE_ADDR: proxy },
          header: "X-Forwarded-For",
          expected: null,
        };
      case "proxy-remote-addr-header":
        // 'REMOTE_ADDR' is deliberately not a valid HTTP header name here.
        return {
          server: { HTTP_REMOTE_ADDR: ips[0], REMOTE_ADDR: proxy },
          header: "REMOTE_ADDR",
          expected: null,
        };
      case "direct-valid":
        return { server: { REMOTE_ADDR: ips[0] }, header: "", expected: ips[0] };
      default:
        return { server: { REMOTE_ADDR: "garbage" }, header: "", expected: null };
    }
  });

propTest(
  "rateLimitClientIp trusts only the configured source",
  property(ipScenarioGen, async (scenario, cx) => {
    cx.collect(scenario.expected === null ? "no-client-ip" : "client-ip");
    const result = await callPhp("rateLimitClientIp", scenario.server, scenario.header);
    expect(result, "rate-limit-client-ip").toBe(scenario.expected);
  }),
);

// ---------------------------------------------------------------------------
// mailerContextSummary(): transport context is logged, but no secret value
// from any config key may ever appear in the summary.
// ---------------------------------------------------------------------------

const secretGen = gen
  .string({ minLength: 6, maxLength: 10, charset: "alphanumeric" })
  .map((s) => `s3cr3t-${s}`);

const mailContextGen = gen
  .tuple(
    secretGen,
    secretGen,
    secretGen,
    secretGen,
    secretGen,
    gen.constantFrom("smtp.example.com", "mail.example.org", ""),
    gen.constantFrom("sender@example.com", ""),
    gen.constantFrom("dest@example.com", "info@example.org", ""),
    gen.constantFrom("phpmailer", "native"),
  )
  .map(([m0, m1, m2, m3, m4, host, username, receiver, mailerType]) => ({
    secrets: [m0, m1, m2, m3, m4],
    host,
    username,
    receiver,
    mailerType,
    config: { mailer_type: mailerType, receiver_email: receiver, password: m0 },
    mailerConfig: {
      auth_type: "password",
      host,
      port: 587,
      encryption: "tls",
      username,
      from_email: username,
      password: m1,
      client_secret: m2,
      oauth_refresh_token: m3,
      api_key: m4,
    },
  }));

propTest(
  "mailerContextSummary logs context without leaking secrets",
  property(mailContextGen, async (ctx) => {
    const summary = (await callPhp(
      "mailerContextSummary",
      ctx.config,
      ctx.mailerConfig,
    )) as string;
    for (const secret of ctx.secrets) {
      expect(summary.includes(secret), "mailer-summary-no-secret-leak").toBe(false);
    }
    expect(summary, "mailer-summary-host").toContain(`host=${ctx.host === "" ? "-" : ctx.host}`);
    expect(summary, "mailer-summary-receiver").toContain(
      `receiver=${ctx.receiver === "" ? "-" : ctx.receiver}`,
    );
    expect(summary, "mailer-summary-mailer").toContain(`mailer=${ctx.mailerType}`);
    expect(summary, "mailer-summary-auth").toContain("auth=password");
    expect(summary, "mailer-summary-port").toContain("port=587");
    expect(summary, "mailer-summary-encryption").toContain("encryption=tls");
    const dash = (v: string) => (v === "" ? "-" : v);
    expect(summary, "mailer-summary-username").toContain(`username=${dash(ctx.username)}`);
    expect(summary, "mailer-summary-from").toContain(`from=${dash(ctx.username)}`);
    expect(summary.split(" "), "mailer-summary-field-count").toHaveLength(8);
  }),
);
