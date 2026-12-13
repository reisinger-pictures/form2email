/**
 * Shared NDJSON client for the PHP bridge (tests/tear/php-bridge.php).
 *
 * One long-lived PHP process serves every call of every tear property test
 * file; calls are serialised through a promise queue so request/response
 * lines can never interleave. The bridge is killed after each test file and
 * lazily respawned by the next call.
 *
 * Respawn safety (the bridge is shared across test files in one process, and
 * a killed process's events can arrive after its replacement already
 * spawned): every handler captures its own process handle and ignores
 * events once `bridge` points elsewhere, the line buffer is reset on spawn,
 * and the process handle is captured inside the serialised queue task —
 * never at call time, where it could already be the dying process.
 */
import { afterAll } from "bun:test";
import { spawn, type ChildProcessWithoutNullStreams } from "node:child_process";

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
  // Fresh process: no stale NDJSON bytes or waiters may leak into its stream.
  buffer = "";
  waiters = [];
  const proc = spawn("php", [new URL("./php-bridge.php", import.meta.url).pathname], {
    stdio: ["pipe", "pipe", "pipe"],
  });
  bridge = proc;
  proc.stdout.setEncoding("utf8");
  proc.stdout.on("data", (chunk: string) => {
    if (bridge !== proc) return; // stale process: its lines belong to a dead bridge
    buffer += chunk;
    let idx: number;
    while ((idx = buffer.indexOf("\n")) >= 0) {
      const line = buffer.slice(0, idx);
      buffer = buffer.slice(idx + 1);
      waiters.shift()?.resolve(line);
    }
  });
  proc.stderr.on("data", (chunk: Buffer) => process.stderr.write(chunk));
  // A dead bridge must fail fast instead of hanging every pending call.
  // Identity-guarded: a late exit/error from a replaced process must never
  // clobber the bridge that superseded it.
  const onDead = (err: Error) => {
    if (bridge !== proc) return;
    failAllWaiters(err);
    bridge = null;
  };
  proc.on("error", onDead);
  proc.on("exit", (code) => onDead(new Error(`php-bridge exited with code ${code}`)));
  proc.stdin.on("error", (err) => onDead(err instanceof Error ? err : new Error(String(err))));
  return proc;
}

/**
 * Calls an allow-listed bridge dispatch (pure helpers, plus `loadConfig` as
 * the sole non-pure dispatch — see tests/tear/php-bridge.php).
 *
 * @param fn   Bridge dispatch name (see tests/tear/php-bridge.php).
 * @param args JSON-serialisable arguments forwarded to the PHP dispatch.
 * @returns The dispatch's return value, decoded from the bridge response.
 */
export async function callPhp(fn: string, ...args: unknown[]): Promise<unknown> {
  const task = queue.then(async () => {
    // Captured inside the serialised task: by the time this runs, `bridge`
    // is the live process (respawned if afterAll killed the previous one).
    const proc = ensureBridge();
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
  // Synchronous detach first: the next file's ensureBridge() must spawn a
  // fresh process instead of writing to this dying one; its late exit
  // event is neutralised by the identity guard in onDead.
  const proc = bridge;
  bridge = null;
  buffer = "";
  proc?.kill();
});
