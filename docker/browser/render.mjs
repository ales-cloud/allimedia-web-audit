import { chromium } from 'playwright';
import axe from 'axe-core';
import { sandbox } from './sandbox.mjs';
import { resource } from './broker.mjs';
import { previewPng } from './preview.mjs';

let phase = 'input';
const progress = async (name) => {
  if (process.connected) await new Promise((resolve) => process.send({ operation: 'progress', phase: name }, resolve));
  if (process.env.BROWSER_TEST_HOLD === name) await new Promise((resolve) => setTimeout(resolve, 10000));
};
process.on('uncaughtException', (error) => {
  if (!process.connected) return process.exit(2);
  process.send({ operation: 'failure', phase, kind: error instanceof TypeError ? 'type' : 'runtime' }, () => process.exit(2));
});

let bytes = Buffer.alloc(0);
for await (const chunk of process.stdin) {
  bytes = Buffer.concat([bytes, chunk]);
  if (bytes.length > 1100000) throw new Error('input_limit');
}
const input = JSON.parse(bytes.toString('utf8'));
if (!['offline', 'live'].includes(input.mode ?? 'offline')) throw new Error('invalid_mode');
const live = input.mode === 'live';
const origin = new URL(input.url);
if (input.operation !== 'render' || !['http:', 'https:'].includes(origin.protocol) || origin.username || origin.password || origin.search || origin.port || !/^[a-z0-9.-]+$/.test(origin.hostname) || /^\d/.test(origin.hostname) || origin.hostname === 'localhost' || origin.hostname.endsWith('.localhost') || /(^|\.)allimedia\.cz$/.test(origin.hostname)) throw new Error('invalid_request');
if (typeof input.html !== 'string' || Buffer.byteLength(input.html) > 524288) throw new Error('input_limit');
const sizes = { desktop: [1440, 900], mobile: [390, 844], mobile_small: [375, 812], tablet: [768, 1024] };
if (!Array.isArray(input.viewports) || input.viewports.length < 1 || input.viewports.length > 2 || new Set(input.viewports).size !== input.viewports.length || input.viewports.some((key) => !Object.hasOwn(sizes, key))) throw new Error('invalid_viewport');
await progress('preparing');
const verification = await sandbox();
const browser = await chromium.launch({ chromiumSandbox: true, channel: 'chromium', timeout: 10000 });
const results = [];
const receivedAt = new Date().toISOString();
let totalFiles = 0, totalRequests = 0;
try {
  for (const key of input.viewports) {
    const [width, height] = sizes[key];
    // Pevný CSS viewport bez automatického mobilního oddálení u přetékající stránky.
    const context = await browser.newContext({ viewport: { width, height }, deviceScaleFactor: 1, isMobile: false, hasTouch: key.startsWith('mobile'), serviceWorkers: 'block', acceptDownloads: false, permissions: [] });
    let requested = 0, blocked = 0, successful = 0, errors = 0, pendingRequests = 0, transferred = 0, decoded = 0, redirects = 0, documentDelivered = false;
    let expectedDocument = origin.href;
    const failures = [];
    const types = {};
    // Síť není v namespace dostupná ani při obejití těchto aplikačních hooků.
    await context.route('**/*', async (route) => {
      const request = route.request(); requested++;
      if (requested > 40 || (live && ++totalRequests > 40)) process.exit(2);
      types[request.resourceType()] = (types[request.resourceType()] ?? 0) + 1;
      if (live) {
        const type = request.resourceType();
        if (type === 'document' && (request.url() !== expectedDocument || request.frame() !== page.mainFrame() || ++redirects > 6)) {
          blocked++;
          failures.push({ type, reason: 'navigation_denied' });
          return route.abort('blockedbyclient');
        }
        if (type === 'document') { documentDelivered = true; expectedDocument = null; }
        pendingRequests++;
        const result = await resource({ url: request.url(), type, method: request.method() });
        pendingRequests--;
        if (result.error) {
          blocked++; failures.push({ type, reason: result.error });
          return route.abort('blockedbyclient');
        }
        if (result.status >= 400) { errors++; failures.push({ type, reason: 'http_resource_error' }); } else successful++;
        transferred += result.http_bytes; decoded += result.body_bytes;
        if (transferred > 4194304) process.exit(2);
        if (type === 'document' && [301, 302, 303, 307, 308].includes(result.status)) {
          expectedDocument = result.headers.location;
          // Nová explicitní navigace znovu vstoupí do hooku, bez nativní síťové redirect cesty.
          return route.abort('aborted');
        }
        return route.fulfill({ status: result.status, headers: result.headers, body: Buffer.from(result.body_base64, 'base64') });
      }
      if (!documentDelivered && request.url() === origin.href && request.method() === 'GET' && request.isNavigationRequest()) {
        documentDelivered = true;
        successful++;
        return route.fulfill({ status: 200, contentType: 'text/html; charset=utf-8', body: input.html });
      }
      blocked++;
      failures.push({ type: request.resourceType(), reason: 'offline_resource_denied' });
      return route.abort('blockedbyclient');
    });
    await context.routeWebSocket('**/*', (socket) => { requested++; if (requested > 40 || (live && ++totalRequests > 40)) process.exit(2); blocked++; types.websocket = (types.websocket ?? 0) + 1; failures.push({ type: 'websocket', reason: 'websocket_denied' }); socket.close(); });
    const page = await context.newPage();
    page.setDefaultTimeout(5000);
    page.on('popup', (popup) => popup.close().catch(() => {}));
    page.on('dialog', (dialog) => dialog.dismiss().catch(() => {}));
    let scriptErrors = 0;
    page.on('pageerror', () => { scriptErrors++; });
    await page.addInitScript(() => {
      globalThis.__auditMeasurements = { lcp: null, cls: null, longTasks: null };
      const observe = (type, onEntries) => {
        if (!PerformanceObserver.supportedEntryTypes.includes(type)) return;
        new PerformanceObserver((list) => onEntries(list.getEntries())).observe({ type, buffered: true });
      };
      observe('largest-contentful-paint', (entries) => { globalThis.__auditMeasurements.lcp = entries.at(-1)?.startTime ?? null; });
      let shift = 0, windowStart = 0, lastShift = 0, best = 0;
      if (PerformanceObserver.supportedEntryTypes.includes('layout-shift')) globalThis.__auditMeasurements.cls = 0;
      observe('layout-shift', (entries) => {
        for (const e of entries) if (!e.hadRecentInput) {
          if (e.startTime - lastShift > 1000 || e.startTime - windowStart > 5000) { shift = 0; windowStart = e.startTime; }
          lastShift = e.startTime; shift += e.value; best = Math.max(best, shift);
        }
        globalThis.__auditMeasurements.cls = best;
      });
      if (PerformanceObserver.supportedEntryTypes.includes('longtask')) globalThis.__auditMeasurements.longTasks = 0;
      observe('longtask', (entries) => { globalThis.__auditMeasurements.longTasks += entries.length; });
    });
    phase = 'navigation';
    await progress('rendering');
    let navigation = origin.href;
    while (true) {
      try { await page.goto(navigation, { waitUntil: 'domcontentloaded', timeout: 8000 }); break; }
      catch (error) {
        if (!live || expectedDocument === null || expectedDocument === navigation) throw error;
        navigation = expectedDocument;
      }
    }
    let loaded = true;
    if (live) {
      try { await page.waitForLoadState('load', { timeout: 6000 }); } catch { loaded = false; }
    }
    await page.waitForTimeout(500);
    if (live && !await page.evaluate(() => document.fonts.status === 'loaded' && [...document.images].every((image) => image.loading === 'lazy' || (image.complete && image.naturalWidth > 0)))) loaded = false;
    phase = 'measurement';
    await progress('performance');
    const measurement = await page.evaluate(() => {
      const all = [...document.querySelectorAll('body *')].slice(0, 2000);
      const visible = all.filter((e) => { const r = e.getBoundingClientRect(); return r.width > 0 && r.height > 0 && getComputedStyle(e).visibility !== 'hidden'; });
      const offscreen = visible.filter((e) => { const r = e.getBoundingClientRect(); return r.left < -1 || r.right > innerWidth + 1; });
      const interactive = visible.filter((e) => e.matches('a[href],button,input:not([type=hidden]),select,textarea,[role=button]'));
      const rectangle = (e) => { const r = e.getBoundingClientRect(); return { element: `element-${all.indexOf(e)}`, x: r.x, y: r.y, width: r.width, height: r.height }; };
      const small = interactive.filter((e) => { const r = e.getBoundingClientRect(); return (r.width < 24 || r.height < 24) && !(e.tagName === 'A' && getComputedStyle(e).display === 'inline'); }).slice(0, 100);
      const tight = small.filter((e, i) => { const a = e.getBoundingClientRect(); return small.some((other, j) => { if (i === j) return false; const b = other.getBoundingClientRect(); return Math.hypot(a.x + a.width / 2 - b.x - b.width / 2, a.y + a.height / 2 - b.y - b.height / 2) < 24; }); });
      const covered = interactive.filter((e) => { const r = e.getBoundingClientRect(); const x = r.x + r.width / 2, y = r.y + r.height / 2; if (x < 0 || x >= innerWidth || y < 0 || y >= innerHeight) return false; const top = document.elementFromPoint(x, y); return top && top !== e && !e.contains(top) && !top.contains(e); });
      const navs = all.filter((e) => e.matches('nav,[role=navigation]'));
      const imageIssues = visible.filter((e) => { if (!e.matches('img') || !e.complete || !e.naturalWidth || !e.naturalHeight) return false; const r = e.getBoundingClientRect(); return r.width > e.naturalWidth * 1.5 || (getComputedStyle(e).objectFit === 'fill' && Math.abs((r.width / r.height) / (e.naturalWidth / e.naturalHeight) - 1) > 0.15); });
      const rect = offscreen[0]?.getBoundingClientRect();
      const nav = performance.getEntriesByType('navigation')[0];
      return {
        overflow_px: Math.max(0, document.documentElement.scrollWidth - innerWidth),
        offscreen: offscreen.length,
        small_text: visible.filter((e) => e.childNodes.length > 0 && [...e.childNodes].some((n) => n.nodeType === 3 && n.textContent.trim()) && parseFloat(getComputedStyle(e).fontSize) < 12).length,
        small_targets: interactive.filter((e) => { const r = e.getBoundingClientRect(); return r.width < 24 || r.height < 24; }).length,
        tight_spacing: tight.length, covered_targets: covered.length,
        navigation_hidden: navs.filter((e) => !visible.includes(e)).length, navigation_total: navs.length,
        responsive_image_issues: imageIssues.length,
        elements: { offscreen: offscreen.slice(0, 3).map(rectangle), tight_spacing: tight.slice(0, 3).map(rectangle), covered_targets: covered.slice(0, 3).map(rectangle), responsive_image_issues: imageIssues.slice(0, 3).map(rectangle) },
        oversized_images: visible.filter((e) => e.matches('img') && e.getBoundingClientRect().width > innerWidth + 1).length,
        overflowing_forms: visible.filter((e) => e.matches('input,select,textarea') && e.getBoundingClientRect().right > innerWidth + 1).length,
        sampled_elements: all.length, sample_limited: document.querySelectorAll('body *').length > 2000,
        proof: rect ? { element: `element-${all.indexOf(offscreen[0])}`, x: rect.x, y: rect.y, width: rect.width, height: rect.height } : null,
        document_height: document.documentElement.scrollHeight,
        metrics: { fcp_ms: performance.getEntriesByName('first-contentful-paint')[0]?.startTime ?? null, lcp_ms: globalThis.__auditMeasurements.lcp, cls: globalThis.__auditMeasurements.cls, long_tasks: globalThis.__auditMeasurements.longTasks, ttfb_ms: null, inp_ms: null, render_ms: nav?.domContentLoadedEventEnd ?? null, transferred_bytes: null, decoded_bytes: null },
      };
    });
    phase = 'accessibility';
    await progress('accessibility');
    await page.evaluate(axe.source);
    const accessibility = await page.evaluate(async () => {
      // axe nesmí doplňovat síťové CSS sondy nad již vykreslenou stránkou.
      const data = await axe.run(document, { preload: false, runOnly: { type: 'tag', values: ['wcag2a', 'wcag2aa', 'wcag21aa', 'wcag22aa', 'best-practice'] } });
      const elements = [...document.querySelectorAll('body *')].slice(0, 2000);
      const serialize = (rule) => ({ id: rule.id, count: rule.nodes.length, wcag: rule.tags.filter((tag) => /^wcag\d{3,4}$/.test(tag)), elements: rule.nodes.slice(0, 3).flatMap((node) => {
        let element;
        try { if (typeof node.target[0] === 'string') element = document.querySelector(node.target[0]); } catch {}
        const index = elements.indexOf(element);
        if (index < 0) return [];
        const r = element.getBoundingClientRect();
        if (r.width <= 0 || r.height <= 0) return [];
        return [{ element: `element-${index}`, x: r.x, y: r.y, width: r.width, height: r.height }];
      }) });
      return { violations: data.violations.slice(0, 50).map(serialize), passes: data.passes.slice(0, 100).map((rule) => rule.id), incomplete: data.incomplete.slice(0, 50).map(serialize), inapplicable: data.inapplicable.slice(0, 100).map((rule) => rule.id), version: axe.version };
    });
    phase = 'screenshot';
    await progress('screenshot');
    const screenshot = await page.screenshot({ type: 'png', timeout: 5000 });
    const preview = screenshot.length > 409600 ? await previewPng(browser, screenshot) : null;
    const original = screenshot.length <= 1048576 ? screenshot : null;
    totalFiles += (original?.length ?? 0) + (preview?.length ?? 0);
    if (totalFiles > 4194304) throw new Error('artifact_limit');
    let full = null;
    let proof = null;
    if (!measurement.proof) measurement.proof = accessibility.violations.flatMap((v) => v.elements)[0] ?? null;
    if (preview === null && input.full_page !== true && measurement.proof) {
      const rect = measurement.proof;
      const x = Math.max(0, Math.floor(rect.x)), y = Math.max(0, Math.floor(rect.y));
      const clip = { x, y, width: Math.min(width - x, Math.ceil(rect.width)), height: Math.min(height - y, Math.ceil(rect.height)) };
      if (clip.width > 0 && clip.height > 0) {
        const overlay = await page.evaluateHandle((rect) => { const element = document.createElement('div'); Object.assign(element.style, { position: 'fixed', left: rect.x + 'px', top: rect.y + 'px', width: rect.width + 'px', height: rect.height + 'px', border: '2px solid #B1D235', boxSizing: 'border-box', pointerEvents: 'none', zIndex: '2147483647' }); document.body.append(element); return element; }, rect);
        const file = await page.screenshot({ type: 'png', clip, timeout: 5000 });
        await overlay.evaluate((element) => element.remove());
        await overlay.dispose();
        if (file.length <= 1048576 && totalFiles + file.length <= 4194304) { proof = file.toString('base64'); totalFiles += file.length; }
      }
    }
    if (preview === null && input.full_page === true && measurement.document_height <= 5000) {
      const file = await page.screenshot({ type: 'png', fullPage: true, timeout: 5000 });
      if (file.length <= 1048576 && totalFiles + file.length <= 4194304) { full = file.toString('base64'); totalFiles += file.length; }
    }
    const state = live ? (loaded && pendingRequests === 0 && blocked === 0 && errors === 0 && scriptErrors === 0 ? 'complete' : 'partial') : 'offline';
    const javascriptState = scriptErrors > 0 ? 'errors_observed' : failures.some((f) => f.type === 'script') ? 'scripts_unavailable' : (types.script ?? 0) > 0 ? 'external_scripts_observed' : 'no_external_scripts_observed';
    results.push({ key, width, height, captured_at: new Date().toISOString(), render_state: state, measurement, accessibility, network: { requested, blocked, successful, errors, pending: pendingRequests, script_errors: scriptErrors, javascript_state: javascriptState, types, failures: failures.slice(0, 20), transferred_bytes: live ? transferred : null, decoded_bytes: live ? decoded : null }, screenshot: original?.toString('base64') ?? null, preview_screenshot: preview?.toString('base64') ?? null, full_screenshot: full, proof_screenshot: proof });
    await context.close();
  }
  process.stdout.write(JSON.stringify({ schema: 1, source: live ? 'chromium_live' : 'chromium_snapshot', sandbox: verification, engine: browser.version(), measured_at: receivedAt, viewports: results }) + '\n');
} catch (error) {
  if (process.connected) await new Promise((resolve) => process.send({ operation: 'failure', phase, kind: error instanceof TypeError ? 'type' : 'runtime' }, resolve));
  throw error;
} finally { await browser.close(); if (process.connected) process.disconnect(); }
