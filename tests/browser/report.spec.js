import { test, expect } from '@playwright/test';
import AxeBuilder from '@axe-core/playwright';
import { readFileSync } from 'node:fs';

test('Skutečný interní report: nálezy, přístupnost a responzivita', async ({ page, baseURL }, testInfo) => {
    // Vizuální test používá HTML vytvořené skutečným E2E auditem, autorizaci ověřuje PHP sada.
    const html = readFileSync('storage/app/private/phase3-report.html', 'utf8');
    const manifest = JSON.parse(readFileSync('public/build/manifest.json', 'utf8'));
    expect(html, 'Po frontend buildu obnovte report pomocí scripts/test-audit.sh.').toContain(manifest['resources/css/app.css'].file);
    const origin = new URL(baseURL).origin;
    const external = [];
    await page.route('**/*', route => {
        const url = new URL(route.request().url());
        if (url.origin !== origin) {
            external.push(url.origin);
            return route.abort();
        }
        return route.continue();
    });
    await page.goto('/');
    await page.setContent(html.replaceAll('http://localhost:8080', origin));
    // document.open v setContent odstraní listenery; načteme skutečný bundle pro nový dokument.
    await page.addScriptTag({ type: 'module', url: `${origin}/build/${manifest['resources/js/app.js'].file}?ui-report` });
    await expect(page.getByRole('heading', { level: 1 })).toHaveText('fixture.example.com');
    await expect(page.getByRole('status').filter({ hasText: 'Dokončeno' })).toHaveText('Dokončeno');
    await expect(page.getByRole('img', { name: 'Allimedia.cz', exact: true })).toBeVisible();
    await expect.poll(() => page.getByRole('img', { name: 'Allimedia.cz', exact: true }).evaluate(img => img.complete && img.naturalWidth === 1400)).toBe(true);
    await expect(page.getByText('Neprovedeno:', { exact: false })).toBeVisible();
    await expect(page.getByRole('heading', { name: 'Detekované technologie', exact: true })).toBeVisible();
    await expect(page.getByRole('cell', { name: /Drupal.*Verze: 11.1.0/ })).toBeVisible();
    await expect(page.getByRole('heading', { level: 2, name: 'AEO / GEO / LLMO', exact: true })).toBeVisible();
    await expect(page.getByRole('navigation', { name: 'Stránkování všech měření' })).toContainText('Strana 1');
    expect(await page.locator('[data-report-result]').count()).toBeLessThanOrEqual(60);
    for (const [rule, name] of [['images.broken','Ověřené interní obrázky'], ['hreflang.targets','Ověřené cíle hreflang'], ['metadata.title_duplicates','Shodné title napříč stránkami'], ['security.nosniff','X-Content-Type-Options'], ['structured.properties','Doporučené vlastnosti entit'], ['transport.tls','Certifikát TLS']]) {
        const filtered = readFileSync(`storage/app/private/phase3-rule-${rule}.html`, 'utf8');
        await page.setContent(filtered.replaceAll('http://localhost:8080', origin));
        await page.addScriptTag({ type: 'module', url: `${origin}/build/${manifest['resources/js/app.js'].file}?ui-${rule}` });
        const details = page.locator('details').filter({ has: page.locator('summary').getByText(name, { exact: true }) }).first();
        await details.locator('summary').click();
        await expect(details.locator('article').first()).toBeVisible();
    }
    await page.setContent(readFileSync('storage/app/private/phase3-rule-links.known_broken.html', 'utf8').replaceAll('http://localhost:8080', origin));
    await page.addScriptTag({ type: 'module', url: `${origin}/build/${manifest['resources/js/app.js'].file}?ui-known-broken` });
    await page.getByText('Ověřené interní chybové URL', { exact: true }).first().click();
    await expect(page.locator('dt').filter({ hasText: 'Ověřené chybové cíle' }).first()).toBeVisible();
    await expect(page.getByText('Prověřte získané chybové URL;', { exact: false }).first()).toBeVisible();
    await expect(page.getByRole('heading', { name: 'Co funguje dobře', exact: true })).toBeVisible();
    await expect(page.getByLabel('Stav kontroly', { exact: true })).toHaveValue('all');
    const result = page.locator('[data-report-result]:visible').first();
    for (const name of ['Výsledek', 'Jednoduché vysvětlení', 'Proč to řešit', 'Důkaz / Jak jsme to zjistili', 'Nezávislé ověření', 'Doporučené řešení']) {
        await expect(result.getByRole('heading', { name, exact: true })).toBeVisible();
    }
    await page.getByLabel('Stav kontroly', { exact: true }).selectOption('pass');
    expect(await page.locator('[data-report-result]:not([hidden])').evaluateAll(items => items.every(item => item.dataset.status === 'pass'))).toBe(true);
    await page.getByLabel('Oblast', { exact: true }).selectOption('aeo');
    await expect(page.locator('[data-report-category="technical"]')).toBeHidden();
    await page.getByLabel('Stav kontroly', { exact: true }).selectOption('info');
    await page.getByLabel('Závažnost', { exact: true }).selectOption('critical');
    await expect(page.locator('[data-filter-status]')).toHaveText('Vybraným filtrům neodpovídá žádný výsledek.');
    await page.getByLabel('Závažnost', { exact: true }).selectOption('all');
    await page.getByLabel('Stav kontroly', { exact: true }).selectOption('all');
    await page.getByLabel('Oblast', { exact: true }).selectOption('all');
    expect(await page.evaluate(() => document.documentElement.scrollWidth > innerWidth)).toBe(false);
    expect(await page.locator('head meta[name="robots"]').getAttribute('content')).toContain('noindex');
    const accessibility = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa', 'wcag21aa', 'wcag22aa']).analyze();
    expect(accessibility.violations).toEqual([]);
    await page.screenshot({ path: `test-results/report-${testInfo.project.name}.png`, fullPage: true });
    await page.getByRole('heading', { name: 'Detekované technologie', exact: true }).scrollIntoViewIfNeeded();
    const technologyTable = page.locator('[role="region"][aria-labelledby="technologies-title"]');
    await technologyTable.focus();
    await expect(technologyTable).toBeFocused();
    await page.screenshot({ path: `test-results/report-technologies-${testInfo.project.name}.png` });
    expect(external).toEqual([]);
});
