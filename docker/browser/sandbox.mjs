import { chromium } from 'playwright';
import { readFile } from 'node:fs/promises';
export async function sandbox() {
  const status = await readFile('/proc/self/status', 'utf8');
  if (process.getuid() !== 1000 || !/^CapEff:\s+0+$/m.test(status) || !/^CapBnd:\s+0+$/m.test(status)) throw new Error('unsafe_process');
  const browser = await chromium.launch({ chromiumSandbox: true, channel: 'chromium', timeout: 10000 });
  try {
    const page = await browser.newPage();
    await page.goto('chrome://sandbox');
    const text = await page.locator('body').innerText();
    for (const name of ['PID namespaces', 'Network namespaces', 'Seccomp-BPF sandbox']) {
      if (!text.includes(`${name}\tYes`)) throw new Error('sandbox_unavailable');
    }
    return { verified: true, engine: browser.version(), namespace: true, seccomp: true };
  } finally { await browser.close(); }
}
