import http from 'node:http';
import { performance } from 'node:perf_hooks';

const origin = 'http://nginx:8080';
const started = performance.now();
const samples = [];
const request = (method, path, headers = {}, body = '') => new Promise((resolve) => {
    const time = performance.now();
    const req = http.request(origin + path, { method, headers, timeout: 10000 }, (res) => {
        let content = '';
        res.on('data', (chunk) => { if (content.length < 131072) content += chunk; });
        res.on('end', () => {
            clearTimeout(deadline);
            const sample = { method, status: res.statusCode, ms: Math.round((performance.now() - time) * 100) / 100 };
            samples.push(sample);
            resolve({ ...sample, content, cookie: res.headers['set-cookie']?.map((value) => value.split(';')[0]).join('; ') });
        });
    });
    const deadline = setTimeout(() => req.destroy(), 10000);
    req.on('timeout', () => req.destroy());
    req.on('error', () => {
        clearTimeout(deadline);
        samples.push({ method, status: 0, ms: performance.now() - time });
        resolve({ status: 0 });
    });
    req.end(body);
});
// Šest návštěvníků, nejvýše 72 požadavků; žádný cizí web nebo skutečný e-mail.
await Promise.all(Array.from({ length: 6 }, async () => {
    for (let i = 0; i < 10; i++) await request('GET', '/');
    const page = await request('GET', '/');
    const token = page.content?.match(/name="_token" value="([^"]+)"/)?.[1];
    if (!token || !page.cookie) throw new Error('Lokální formulář neobsahuje CSRF relaci.');
    const body = new URLSearchParams({ _token: token, url: 'https://fixture.example.test', 'categories[]': 'seo' }).toString();
    const result = await request('POST', '/audits', { Cookie: page.cookie, 'Content-Type': 'application/x-www-form-urlencoded', 'Content-Length': Buffer.byteLength(body), Accept: 'application/json' }, body);
    if (![403, 422, 429, 503].includes(result.status)) throw new Error('Veřejný audit nesmí být spuštěn.');
}));
const seconds = (performance.now() - started) / 1000;
const times = samples.map((sample) => sample.ms).sort((a, b) => a - b);
const statuses = {};
for (const sample of samples) statuses[sample.status] = (statuses[sample.status] ?? 0) + 1;
process.stdout.write(JSON.stringify({ methodology: 'Lokální WSL Docker, šest klientů, veřejný crawler vypnutý; nikoli kapacita VPS.',
    requests: samples.length, concurrency: 6, elapsed_seconds: seconds, requests_per_second: samples.length / seconds,
    p50_ms: times[Math.floor(times.length * 0.5)], p95_ms: times[Math.floor(times.length * 0.95)],
    status_counts: statuses, network_errors: statuses[0] ?? 0, samples }, null, 2) + '\n');
if (statuses[0] || Object.keys(statuses).some((status) => Number(status) >= 500 && Number(status) !== 503)) process.exitCode = 1;
