import { test, expect } from '@playwright/test';
import AxeBuilder from '@axe-core/playwright';
import { createHash } from 'node:crypto';

async function expectOriginalLogo(page) {
    const logo = page.getByRole('img', { name: 'Allimedia.cz', exact: true });
    await expect(logo).toBeVisible();
    await expect(logo).toHaveAttribute('src', /\/images\/branding\/logo-green_trans-bg-webp\.webp$/);
    await expect.poll(() => logo.evaluate(image => image.complete && image.naturalWidth === 1400 && image.naturalHeight === 400)).toBe(true);
    const dimensions = await logo.boundingBox();
    expect(dimensions.width / dimensions.height).toBeCloseTo(3.5, 2);
    expect(dimensions.x).toBeGreaterThanOrEqual(0);
    expect(dimensions.x + dimensions.width).toBeLessThanOrEqual(page.viewportSize().width);
}

test('Český formulář, přesný branding a responzivita', async ({ page, baseURL }, testInfo) => {
    const failures = [];
    const external = [];
    page.on('pageerror', error => failures.push(error.message));
    await page.route('**/*', route => {
        const url = new URL(route.request().url());
        if (url.origin !== new URL(baseURL).origin) {
            external.push(url.origin);
            return route.abort();
        }
        return route.continue();
    });
    await page.goto('/');
    await expectOriginalLogo(page);
    await expect(page.getByRole('heading', { level: 1 })).toHaveText('Allimedia Web Audit');
    await expect(page.getByRole('heading', { name: 'Nechceme shazovat váš web. Chceme vám ukázat fakta.', exact: true })).toBeVisible();
    await page.evaluate(() => document.fonts.ready);
    const visuals = await page.evaluate(() => ({
        overflow: document.documentElement.scrollWidth > innerWidth,
        brand: getComputedStyle(document.documentElement).getPropertyValue('--color-brand').trim().toUpperCase(),
        dark: getComputedStyle(document.documentElement).getPropertyValue('--color-brand-dark').trim().toUpperCase(),
        button: getComputedStyle(document.querySelector('button[type="submit"]')).backgroundColor,
        font: document.fonts.check('16px "Inter Variable"'),
        displayFont: document.fonts.check('16px "Plus Jakarta Sans Variable"'),
        icons: document.querySelectorAll('svg.lucide').length,
    }));
    expect(visuals.overflow).toBe(false);
    expect(visuals.brand).toBe('#B1D235');
    expect(visuals.dark).toBe('#95B11F');
    expect(visuals.button).toBe('rgb(177, 210, 53)');
    expect(visuals.font).toBe(true);
    expect(visuals.displayFont).toBe(true);
    expect(visuals.icons).toBeGreaterThan(3);
    await page.getByRole('button', { name: 'Ověřit zadání' }).hover();
    await expect(page.getByRole('button', { name: 'Ověřit zadání' })).toHaveCSS('background-color', 'rgb(149, 177, 31)');
    await expect(page.getByRole('checkbox', { name: /AEO/ })).toBeDisabled();
    await page.getByLabel('Adresa webu').fill('https://example.test');
    await page.getByRole('button', { name: 'Ověřit zadání' }).click();
    await expect(page.getByRole('status')).toContainText('Žádný sken nebyl spuštěn');
    await page.getByRole('checkbox', { name: /SEO Obsah/ }).uncheck();
    await expect(page.getByRole('checkbox', { name: /AEO/ })).toBeDisabled();
    await page.getByLabel('Adresa webu').fill('https://www.ALLIMEDIA.cz.');
    await page.getByRole('button', { name: 'Ověřit zadání' }).click();
    await expect(page.getByRole('alert')).toContainText('Veřejný audit této domény není povolen.');
    const accessibility = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa', 'wcag21aa', 'wcag22aa']).analyze();
    expect(accessibility.violations).toEqual([]);
    await page.screenshot({ path: `test-results/home-${testInfo.project.name}.png`, fullPage: true });
    expect(failures).toEqual([]);
    expect(external).toEqual([]);
});

test('Přihlášení, ochrana administrace a CSRF', async ({ page, request }, testInfo) => {
    await page.goto('/admin');
    await expect(page).toHaveURL(/\/login$/);
    await expectOriginalLogo(page);
    await expect(page.getByLabel('E-mail')).toBeVisible();
    const accessibility = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa', 'wcag21aa', 'wcag22aa']).analyze();
    expect(accessibility.violations).toEqual([]);
    expect(await page.evaluate(() => document.documentElement.scrollWidth > innerWidth)).toBe(false);
    await page.screenshot({ path: `test-results/login-${testInfo.project.name}.png`, fullPage: true });
    const response = await request.post('/audits', { data: { url: 'https://example.test' } });
    expect(response.status()).toBe(419);
});

test('Favicony, mobilní ikony a manifest jsou platné a dostupné', async ({ page, request, baseURL }) => {
    await page.goto('/');
    const original = page.locator('head link[rel="icon"][type="image/webp"]');
    await expect(original).toHaveAttribute('href', `${baseURL}/images/branding/ico-green_transp-bg.webp`);
    await expect(original).toHaveAttribute('sizes', '1250x1250');

    const links = await page.locator('head link[rel="icon"], head link[rel="apple-touch-icon"]').evaluateAll(elements =>
        elements.map(element => ({ href: element.href, type: element.type || 'image/png', sizes: element.sizes.value })),
    );
    expect(links).toHaveLength(6);
    for (const link of links) {
        const response = await request.get(link.href);
        expect(response.status()).toBe(200);
        expect(response.headers()['content-type']).toContain(link.type);
        const bytes = await response.body();
        if (link.type === 'image/x-icon') {
            expect([...bytes.subarray(0, 6)]).toEqual([0, 0, 1, 0, 3, 0]);
        } else {
            if (link.type === 'image/webp') {
                expect(createHash('sha256').update(bytes).digest('hex')).toBe('034426db901d636f2bf92e65d30ca2c5cbf1d5c1b312f9f5a2f29e0d1b667f2a');
            }
            const dimensions = await page.evaluate(async href => {
                const image = await createImageBitmap(await (await fetch(href)).blob());
                const result = `${image.width}x${image.height}`;
                image.close();
                return result;
            }, link.href);
            expect(dimensions).toBe(link.sizes);
        }
    }
    const manifestLink = page.locator('head link[rel="manifest"]');
    await expect(manifestLink).toHaveAttribute('href', `${baseURL}/site.webmanifest`);
    const manifestResponse = await request.get(await manifestLink.getAttribute('href'));
    expect(manifestResponse.status()).toBe(200);
    expect(manifestResponse.headers()['content-type']).toContain('application/manifest+json');
    const manifest = await manifestResponse.json();
    expect(manifest.name).toBe('Allimedia Web Audit');
    expect(manifest.icons).toHaveLength(2);
    for (const icon of manifest.icons) {
        const response = await request.get(icon.src);
        expect(response.status()).toBe(200);
        expect(response.headers()['content-type']).toContain('image/png');
        const dimensions = await page.evaluate(async src => {
            const image = await createImageBitmap(await (await fetch(src)).blob());
            const result = `${image.width}x${image.height}`;
            image.close();
            return result;
        }, icon.src);
        expect(dimensions).toBe(icon.sizes);
    }
});
