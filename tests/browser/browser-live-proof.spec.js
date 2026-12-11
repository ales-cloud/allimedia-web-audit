import { test, expect } from '@playwright/test';
import AxeBuilder from '@axe-core/playwright';
import { readFile } from 'node:fs/promises';

test('Živý lokální důkaz: stav, branding a skutečné PNG', async ({ page, baseURL }, testInfo) => {
    const root = 'storage/app/private/';
    const html = await readFile(root + 'phase7b-browser-report.html', 'utf8');
    const assets = JSON.parse(await readFile(root + 'phase7b-browser-assets.json', 'utf8'));
    const origin = new URL(baseURL).origin;
    await page.route('**/*', (route) => new URL(route.request().url()).origin === origin ? route.continue() : route.abort());
    await page.route('**/admin/audits/*/screenshots/*', async (route) => {
        const asset = assets.find((a) => route.request().url().includes(a.id));
        if (!asset) return route.abort();
        return route.fulfill({ contentType: 'image/png', body: await readFile(root + `phase7b-${asset.viewport}.png`) });
    });
    await page.goto('/');
    await page.setContent(html.replaceAll('http://localhost:8080', origin));
    await expect(page.getByText('Načtení pozorovaných povolených zdrojů dokončeno').first()).toBeVisible();
    await expect(page.getByText('Metodika 7.1.0-broker.1', { exact: false }).first()).toBeVisible();
    for (const image of await page.locator('figure img').all()) {
        await image.scrollIntoViewIfNeeded();
        await expect.poll(() => image.evaluate((e) => e.complete && e.naturalWidth > 0)).toBe(true);
    }
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth)).toBe(true);
    const axe = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa', 'wcag21aa', 'wcag22aa']).analyze();
    expect(axe.violations).toEqual([]);
    await page.evaluate(() => scrollTo(0, 0));
    await page.screenshot({ path: `test-results/browser-live-proof-${testInfo.project.name}.png` });
});
