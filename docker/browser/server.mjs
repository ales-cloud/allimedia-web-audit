import net from 'node:net';
import { spawn } from 'node:child_process';
import { unlink, chmod, mkdir, rm, readdir } from 'node:fs/promises';
import { randomUUID } from 'node:crypto';
import { sandbox } from './sandbox.mjs';
import { sample, resources } from './resources.mjs';
import { signalOwned, terminateOwned } from './processes.mjs';

const path = '/run/browser/worker.sock';
const pdfRole = process.env.WORKER_ROLE === 'pdf';
const uuid = (value) => typeof value === 'string' && /^[a-f0-9]{8}-(?:[a-f0-9]{4}-){3}[a-f0-9]{12}$/.test(value);
let active = null;
let verification;
try { verification = await sandbox(); } catch { verification = { verified: false }; }
try { await unlink(path); } catch (error) { if (error.code !== 'ENOENT') throw error; }
// Při restartu nezůstává žádný proces předchozího PID namespace.
for (const name of await readdir('/tmp')) if (/^session-[a-f0-9-]{36}$/.test(name)) await rm('/tmp/' + name, { recursive: true, force: true });
const server = net.createServer((socket) => {
  let data = Buffer.alloc(0), accepted = false, child;
  const pending = new Set();
  socket.setTimeout(35000, () => socket.destroy());
  socket.on('error', () => {});
  socket.on('data', async (bytes) => {
    data = Buffer.concat([data, bytes]);
    if (data.length > (pdfRole ? 8000000 : 1100000)) return socket.destroy();
    if (!data.includes(10)) return;
    if (accepted) {
      const lines = data.toString('utf8').split('\n');
      data = Buffer.from(lines.pop());
      for (const line of lines) {
        try {
          const reply = JSON.parse(line);
          if (!child || reply.operation !== 'resource_result' || !pending.delete(reply.id) || Buffer.byteLength(line) > 800000) return socket.destroy();
          child.send(reply, () => {});
        } catch { return socket.destroy(); }
      }
      return;
    }
    accepted = true;
    let input;
    try { input = JSON.parse(data.toString('utf8')); } catch { return socket.end('{"error":"invalid_request"}\n'); }
    data = Buffer.alloc(0);
    if (input.operation === 'health') return socket.end(JSON.stringify({ ok: true, sandbox: verification.verified, busy: active !== null, phase: active?.phase ?? null }) + '\n');
    if (['cancel', 'test_crash'].includes(input.operation)) {
      if (!uuid(input.task_id) || !uuid(input.fence)) return socket.end('{"ok":false}\n');
      if (!active) return socket.end('{"ok":true,"cancelled":false}\n');
      if (active.id !== input.task_id || active.fence !== input.fence) return socket.end('{"ok":false,"cancelled":false}\n');
      const current = active;
      if (input.operation === 'test_crash') {
        if (process.env.BROWSER_TEST_HOOKS !== '1') return socket.end('{"ok":false}\n');
        // Testuje skutečný pád pouze Chromia patřícího aktivní procesní skupině.
        const killed = await signalOwned(current.home, (info) => info.command.includes('/chrome') && !info.command.includes('--type='));
        return socket.end(JSON.stringify({ ok: killed > 0, killed }) + '\n');
      }
      current.cancelled = true;
      current.terminate?.();
      await current.done;
      return socket.end(JSON.stringify({ ok: current.cleaned === true, cancelled: true }) + '\n');
    }
    if (input.operation !== 'render' || ((input.task_id !== undefined || input.fence !== undefined) && (!uuid(input.task_id) || !uuid(input.fence)))) return socket.end('{"error":"invalid_request"}\n');
    if ((input.mode === 'pdf') !== pdfRole) return socket.end('{"error":"invalid_request"}\n');
    if (!verification.verified) return socket.end('{"error":"sandbox_unavailable"}\n');
    if (active) return socket.end('{"error":"browser_busy"}\n');
    const temporary = '/tmp/session-' + randomUUID();
    let resolveDone;
    const current = { id: input.task_id ?? null, fence: input.fence ?? null, home: temporary, phase: 'preparing', cancelled: false, done: new Promise((resolve) => { resolveDone = resolve; }) };
    active = current;
    try { await mkdir(temporary, { mode: 0o700 }); } catch { current.cleaned = true; active = null; resolveDone(); return socket.end('{"error":"browser_failed"}\n'); }
    const started = performance.now(), start = await sample();
    if (current.cancelled) { await rm(temporary, { recursive: true, force: true }); current.cleaned = true; active = null; resolveDone(); return socket.end('{"error":"browser_cancelled"}\n'); }
    const hold = process.env.BROWSER_TEST_HOOKS === '1' && uuid(input.task_id) && ['preparing', 'rendering', 'performance', 'accessibility', 'screenshot'].includes(input.test_hold) ? input.test_hold : '';
    child = spawn(process.execPath, [pdfRole ? '/worker/pdf.mjs' : '/worker/render.mjs'], { detached: true, stdio: ['pipe', 'pipe', 'ignore', 'ipc'], env: { HOME: temporary, TMPDIR: temporary, PATH: '/usr/local/bin:/usr/bin:/bin', PLAYWRIGHT_BROWSERS_PATH: '/ms-playwright', BROWSER_TEST_HOLD: hold } });
    current.child = child;
    let output = Buffer.alloc(0), timedOut = false;
    const terminate = async () => terminateOwned(temporary);
    current.terminate = terminate;
    let peakMemory = start.memory_bytes, peakPids = start.pids;
    const sampler = setInterval(async () => { const data = await sample(); if (data.memory_bytes !== null) peakMemory = Math.max(peakMemory ?? 0, data.memory_bytes); if (data.pids !== null) peakPids = Math.max(peakPids ?? 0, data.pids); }, 500);
    const timer = setTimeout(() => { timedOut = true; terminate(); }, 30000);
    let failureCode = null;
    child.on('message', (request) => {
      if (request.operation === 'progress' && ['preparing', 'rendering', 'performance', 'accessibility', 'screenshot'].includes(request.phase)) {
        current.phase = request.phase;
        if (current.id && !socket.destroyed) socket.write(JSON.stringify({ operation: 'progress', task_id: current.id, fence: current.fence, phase: current.phase }) + '\n');
        return;
      }
      if (request.operation === 'failure' && ['input', 'navigation', 'measurement', 'accessibility', 'screenshot'].includes(request.phase)) {
        failureCode = { input: 'browser_input_failed', navigation: 'browser_navigation_failed', measurement: 'browser_measurement_failed', accessibility: 'browser_accessibility_failed', screenshot: 'browser_screenshot_failed' }[request.phase];
        console.error(JSON.stringify({ event: 'browser_failed', phase: request.phase, kind: request.kind === 'type' ? 'type' : 'runtime' }));
        return;
      }
      if (input.mode !== 'live' || request.operation !== 'resource' || typeof request.id !== 'string' || pending.size > 0 || JSON.stringify(request).length > 4096) return terminate();
      pending.add(request.id);
      if (!socket.destroyed) socket.write(JSON.stringify(request) + '\n');
    });
    child.stdout.on('data', (chunk) => { output = Buffer.concat([output, chunk]); if (output.length > 6500000) terminate(); });
    child.on('error', terminate);
    child.on('close', async (code) => {
      clearTimeout(timer); clearInterval(sampler); current.cleaned = await terminate();
      const telemetry = resources(start, await sample(), peakMemory, peakPids, performance.now() - started);
      await rm(temporary, { recursive: true, force: true }).catch(() => {});
      if (active === current) active = null;
      resolveDone();
      if (!current.cleaned) { console.error(JSON.stringify({ event: 'browser_cleanup_failed' })); process.exit(2); }
      if (!socket.destroyed) {
        let result = { error: current.cancelled ? 'browser_cancelled' : timedOut ? 'browser_timeout' : failureCode ?? 'browser_failed' };
        if (code === 0 && !current.cancelled && output.length <= 6500000) { try { result = JSON.parse(output.toString()); } catch {} }
        result.resources = telemetry;
        socket.end(JSON.stringify(result) + '\n');
      }
    });
    socket.on('close', terminate);
    child.stdin.on('error', () => {});
    child.stdin.end(JSON.stringify(input));
  });
});
server.listen(path, async () => { await chmod(path, 0o600); });
process.on('SIGTERM', () => { if (active) active.cancelled = true; active?.terminate?.(); server.close(() => process.exit(0)); });
