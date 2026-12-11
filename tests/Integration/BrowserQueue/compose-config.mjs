import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

const { services } = JSON.parse(readFileSync(0, 'utf8'));
assert.deepEqual(services['browser-queue'].command, [
    'php', 'artisan', 'queue:work', 'redis', '--queue=browser-priority,browser',
    '--sleep=1', '--tries=40', '--timeout=45', '--max-time=3600', '--max-jobs=100', '--memory=192',
]);
assert.equal(services['browser-queue'].environment.BROWSER_QUEUE_CONSUMER, 'true');
assert.equal(services.browser.network_mode, 'none');
assert.equal(services.browser.read_only, true);
assert.deepEqual(services.browser.cap_drop, ['ALL']);
assert.equal(services.browser.mem_limit, '805306368');
assert.equal(services['browser-queue'].mem_limit, '268435456');
console.log('PASS: Obě browserové fronty jsou jediný argument; renderer zůstává bez sítě, read-only, bez capabilities a s původními paměťovými limity.');
