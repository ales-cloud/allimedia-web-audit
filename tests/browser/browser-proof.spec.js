import { test, expect } from '@playwright/test';
import AxeBuilder from '@axe-core/playwright';
import { readFile } from 'node:fs/promises';

test('Privátní browserové důkazy: galerie, podmínky a mobilní čitelnost', async ({ page, baseURL }, testInfo) => {
    const root = 'storage/app/private/';
    const html = await readFile(root + 'phase7-browser-report.html', 'utf8');
    const assets = JSON.parse(await readFile(root + 'phase7-browser-assets.json', 'utf8'));
    const origin = new URL(baseURL).origin;
    const external = [];
    await page.route('**/*', (route) => {
        if (new URL(route.request().url()).origin !== origin) {
            external.push(route.request().url());
            return route.abort();
        }
        return route.continue();
    });
    await page.route('**/admin/audits/*/screenshots/*', async (route) => {
        const asset = assets.find((a) => route.request().url().includes(a.id));
        if (!asset) return route.abort();
        await route.fulfill({ contentType: 'image/png', body: await readFile(root + `phase7-${asset.viewport}.png`) });
    });
    await page.goto('/');
    await page.setContent(html.replaceAll('http://localhost:8080', origin));
    await expect(page.getByRole('heading', { name: 'Privátní obrazové důkazy' })).toBeVisible();
    await expect(page.getByText('Síťové TTFB', { exact: true }).first()).toBeVisible();
    await expect(page.getByText('Naměřený prvek', { exact: false }).first()).toBeVisible();
    for (const image of await page.locator('figure img').all()) {
        await image.scrollIntoViewIfNeeded();
        await expect(image).toBeVisible();
        await expect.poll(() => image.evaluate((e) => e.complete && e.naturalWidth > 0)).toBe(true);
    }
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth)).toBe(true);
    const axe = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa', 'wcag21aa', 'wcag22aa']).analyze();
    expect(axe.violations).toEqual([]);
    expect(external).toEqual([]);
    await page.evaluate(() => scrollTo(0, 0));
    await page.screenshot({ path: `test-results/browser-proof-${testInfo.project.name}.png` });
});
