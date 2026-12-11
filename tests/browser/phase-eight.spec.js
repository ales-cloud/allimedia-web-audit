import { test, expect } from '@playwright/test';
import AxeBuilder from '@axe-core/playwright';
import { readFileSync } from 'node:fs';

test('Graf entit: skutečné vykreslení, ovládání, textová alternativa a skóre', async ({ page, baseURL }, testInfo) => {
    const html = readFileSync('storage/app/private/phase8-report.html', 'utf8');
    const manifest = JSON.parse(readFileSync('public/build/manifest.json', 'utf8'));
    expect(html).toContain(manifest['resources/css/app.css'].file);
    const origin = new URL(baseURL).origin;
    const external = [];
    await page.route('**/*', route => {
        if (new URL(route.request().url()).origin !== origin) {
            external.push(route.request().url());
            return route.abort();
        }
        return route.continue();
    });
    await page.goto('/');
    await page.setContent(html.replaceAll('http://localhost:8080', origin));
    await page.addScriptTag({ type: 'module', url: `${origin}/build/${manifest['resources/js/app.js'].file}?phase8-graph` });
    const graph = page.locator('[data-entity-graph]');
    await graph.scrollIntoViewIfNeeded();
    await expect(graph).toHaveAttribute('data-entity-ready', 'true');
    await expect(graph.locator('[data-entity-selection] option')).toHaveCount(3);
    await expect.poll(() => graph.locator('canvas').evaluateAll(canvases => canvases.reduce((sum, canvas) => {
        const pixels = canvas.getContext('2d').getImageData(0, 0, canvas.width, canvas.height).data;
        let painted = 0;
        for (let i = 3; i < pixels.length; i += 4) if (pixels[i] > 0) painted++;
        return sum + painted;
    }, 0))).toBeGreaterThan(100);
    await graph.getByLabel('Entita', { exact: true }).selectOption({ label: 'Organization 1' });
    await expect(graph.locator('[data-entity-detail]')).toContainText('Konflikt deklarací.');
    await expect(graph.locator('[data-entity-detail]')).toContainText('Person 2 → publisher → Organization 1');
    await graph.getByRole('button', { name: 'Přiblížit graf', exact: true }).click();
    await graph.getByRole('button', { name: 'Oddálit graf', exact: true }).click();
    await graph.getByRole('button', { name: 'Zobrazit celý graf', exact: true }).click();
    await graph.locator('summary').click();
    await expect(graph.getByText('Product 3 · Izolovaná entita', { exact: true })).toBeVisible();
    await expect(graph.getByText('Person 2 → publisher → Organization 1', { exact: true })).toBeVisible();
    await page.screenshot({ path: `test-results/entity-graph-${testInfo.project.name}.png` });
    await graph.getByLabel('Stránka', { exact: true }).selectOption('1');
    await expect(graph.locator('[data-entity-detail]')).not.toHaveText('');
    await expect(page.getByRole('heading', { name: 'Co funguje dobře', exact: true })).toBeVisible();
    await expect(page.getByRole('link', { name: /PDF/ }).first()).toBeVisible();
    expect(await page.evaluate(() => document.documentElement.scrollWidth > innerWidth)).toBe(false);
    const accessibility = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa', 'wcag21aa', 'wcag22aa']).analyze();
    expect(accessibility.violations).toEqual([]);
    expect(external).toEqual([]);
});
