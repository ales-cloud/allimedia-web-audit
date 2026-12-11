import { chromium } from 'playwright';
import { readFile } from 'node:fs/promises';
import assert from 'node:assert/strict';

const origin = 'http://nginx:8080';
const browser = await chromium.launch();
try {
    const page = await browser.newPage({ viewport: { width: 794, height: 1123 } });
    const external = [];
    await page.route('**/*', route => {
        const url = new URL(route.request().url());
        if (url.origin !== origin) {
            external.push(url.href);
            return route.abort();
        }
        return route.continue();
    });
    await page.goto(origin);
    await page.setContent(await readFile('storage/app/private/branding-preview.html', 'utf8'));
    await page.evaluate(() => document.fonts.ready);
    await page.emulateMedia({ media: 'print' });

    const logo = page.getByRole('img', { name: 'Allimedia.cz' });
    await logo.evaluate(image => image.decode());
    const visual = await logo.evaluate(image => ({
        naturalWidth: image.naturalWidth,
        naturalHeight: image.naturalHeight,
        width: image.getBoundingClientRect().width,
        height: image.getBoundingClientRect().height,
        embedded: image.src.startsWith('data:image/webp;base64,'),
    }));
    assert.equal(visual.naturalWidth, 1400);
    assert.equal(visual.naturalHeight, 400);
    assert.equal(visual.embedded, true);
    assert.ok(Math.abs(visual.width / visual.height - 3.5) < 0.01);
    assert.equal(await page.locator('header').evaluate(el => getComputedStyle(el).borderBottomColor), 'rgb(177, 210, 53)');
    assert.equal(await page.locator('footer').evaluate(el => getComputedStyle(el).borderTopColor), 'rgb(149, 177, 31)');
    assert.equal(await page.evaluate(() => document.fonts.check('16px "Inter Variable"') && document.fonts.check('16px "Plus Jakarta Sans Variable"')), true);
    assert.deepEqual(external, []);

    await page.screenshot({ path: 'test-results/report-branding.png', fullPage: true });
    const pdf = await page.pdf({ path: 'test-results/report-branding.pdf', format: 'A4', printBackground: true });
    assert.equal(pdf.subarray(0, 4).toString(), '%PDF');
    assert.ok(pdf.length > 1000);
    console.log(JSON.stringify({ logo: visual, externalRequests: external.length, pdfBytes: pdf.length, result: 'OK' }));
} finally {
    await browser.close();
}
