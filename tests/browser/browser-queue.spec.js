import { test, expect } from '@playwright/test';
import AxeBuilder from '@axe-core/playwright';
import { readFile } from 'node:fs/promises';

test('Browserová fronta: skutečné stavy, prostředky a mobilní čitelnost', async ({ page, baseURL }, testInfo) => {
    const html = await readFile('storage/app/private/phase7c-browser-tasks.html', 'utf8');
    const manifest = JSON.parse(await readFile('public/build/manifest.json', 'utf8'));
    expect(html, 'Po frontend buildu obnovte přehled pomocí scripts/test-browser-queue.sh.').toContain(manifest['resources/css/app.css'].file);
    const origin = new URL(baseURL).origin;
    const external = [];
    await page.route('**/*', (route) => {
        if (new URL(route.request().url()).origin !== origin) {
            external.push(route.request().url());
            return route.abort();
        }
        return route.continue();
    });
    await page.goto('/');
    await page.setContent(html.replaceAll('http://localhost:8080', origin));
    await page.addScriptTag({ type: 'module', url: `${origin}/build/${manifest['resources/js/app.js'].file}?ui-browser-queue` });
    await expect(page.locator('button[type="submit"] svg').first()).toBeVisible();
    await expect(page.getByRole('heading', { name: 'Browserové úlohy' })).toBeVisible();
    await expect(page.getByRole('columnheader', { name: 'Prostředky' })).toBeVisible();
    await expect(page.getByText('Zrušeno', { exact: true }).first()).toBeVisible();
    const overview = page.getByRole('region', { name: 'Přehled browserových úloh' });
    await overview.focus();
    await expect(overview).toBeFocused();
    expect(await overview.locator('tbody a').first().evaluate((link) => link.getBoundingClientRect().height)).toBeLessThan(30);
    if (testInfo.project.name === 'mobile') {
        expect(await overview.evaluate((element) => element.scrollWidth > element.clientWidth)).toBe(true);
    }
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth)).toBe(true);
    const axe = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa', 'wcag21aa', 'wcag22aa']).analyze();
    expect(axe.violations).toEqual([]);
    expect(external).toEqual([]);
    await page.evaluate(() => {
        document.activeElement?.blur();
        scrollTo(0, 0);
    });
    await page.screenshot({ path: `test-results/browser-queue-${testInfo.project.name}.png` });
});
