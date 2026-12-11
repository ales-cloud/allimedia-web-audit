import { readFile, readdir, access } from 'node:fs/promises';
import net from 'node:net';
import dgram from 'node:dgram';
import { chromium } from 'playwright';
import { sandbox } from './sandbox.mjs';
const verified = await sandbox();
if (!verified.verified) throw new Error('sandbox_unavailable');
const interfaces = await readdir('/sys/class/net');
if (interfaces.length !== 1 || interfaces[0] !== 'lo') throw new Error('network_exposed');
if ((await readdir('/tmp')).some((name) => name.startsWith('session-'))) throw new Error('temporary_session_leak');
const mounts = (await readFile('/proc/self/mountinfo', 'utf8')).trim().split('\n').map((line) => line.split(' '));
if (!mounts.some((fields) => fields[4] === '/' && fields[5].split(',').includes('ro'))) throw new Error('root_writable');
const status = await readFile('/proc/self/status', 'utf8');
for (const cap of ['CapInh', 'CapPrm', 'CapEff', 'CapBnd', 'CapAmb']) if (!new RegExp(`^${cap}:\\s+0+$`, 'm').test(status)) throw new Error('capabilities_exposed');
for (const path of ['/var/run/docker.sock', '/worker/.env', '/var/www/html']) {
  try { await access(path); throw new Error('sensitive_mount'); } catch (e) { if (e.code !== 'ENOENT') throw e; }
}
let checks = 0;
for (const host of ['127.0.0.1', '::1', '10.0.0.1', '172.16.0.1', '192.168.1.1', '169.254.169.254', '168.63.129.16', 'fd00::1', '::ffff:127.0.0.1', '93.184.216.2', '172.30.85.2', 'fc00:85::2', '93.184.216.3']) {
  for (const port of [80, 443, 5432, 6379]) {
    await new Promise((resolve, reject) => {
      const socket = net.connect({ host, port });
      socket.setTimeout(100, () => { socket.destroy(); resolve(); });
      socket.on('error', () => { socket.destroy(); resolve(); });
      socket.on('connect', () => { socket.destroy(); reject(new Error('egress_exposed')); });
    });
    checks++;
  }
}
for (const [type, host] of [['udp4', '93.184.216.3'], ['udp6', '2001:4860:7::3']]) {
  await new Promise((resolve, reject) => {
    const socket = dgram.createSocket(type);
    const timer = setTimeout(() => { socket.close(); resolve(); }, 150);
    socket.on('error', () => { clearTimeout(timer); socket.close(); resolve(); });
    socket.on('message', () => { clearTimeout(timer); socket.close(); reject(new Error('dns_exposed')); });
    const query = Buffer.from('123401000001000000000000076669787475726504746573740000010001', 'hex');
    socket.send(query, 53, host, () => {});
  });
}
for (const proxy of [undefined, { server: 'http://93.184.216.2:80' }]) {
  const browser = await chromium.launch({ chromiumSandbox: true, channel: 'chromium', proxy, timeout: 10000 });
  try {
    const page = await browser.newPage();
    for (const url of ['http://93.184.216.2/browser/good', 'http://172.30.85.2/browser/good', 'http://[fc00:85::2]/browser/good', 'http://169.254.169.254/']) {
      let reached = false;
      try { await page.goto(url, { timeout: 1000 }); reached = true; } catch {}
      if (reached) throw new Error('chromium_egress_exposed');
    }
  } finally { await browser.close(); }
}
console.log(`OK sandbox Chromium ${verified.engine}, namespace/seccomp; nulové capabilities, read-only root, tmp uklizené, pouze loopback; ${checks} raw TCP, 2 UDP DNS a 8 přímých/proxy Chromium pokusů odmítnuto.`);
