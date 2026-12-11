import { test, expect } from '@playwright/test';
import { readFileSync } from 'node:fs';
import AxeBuilder from '@axe-core/playwright';

const pairing = JSON.parse(readFileSync('.artifacts/manual-test/wp-public.json', 'utf8'));
const formUrl = `/?page_id=${pairing.page}`;
test('Aktualizace aktivního pluginu obnoví menu administrátora bez CLI a bez přístupu redaktora', async ({ page }) => {
    if (process.env.MANUAL_UI_STAGE === 'delivery') test.skip();
    await page.goto('/wp-login.php');
    await page.locator('#user_login').fill('permission-editor');
    await page.locator('#user_pass').fill('Fixture-Only-Editor-10D!');
    await Promise.all([page.waitForURL(/\/wp-admin\//), page.locator('#wp-submit').click()]);
    await expect(page.locator('#toplevel_page_allimedia-leads')).toHaveCount(0);
    const denied = await page.goto('/wp-admin/admin.php?page=allimedia-leads-settings');
    expect(denied.status()).toBe(403);
    await page.context().clearCookies();
    await page.goto('/wp-login.php');
    await page.locator('#user_login').fill('manual');
    await page.locator('#user_pass').fill('Fixture-Only-Manual-10C!');
    await Promise.all([page.waitForURL(/\/wp-admin\//), page.locator('#wp-submit').click()]);
    await expect(page.locator('#toplevel_page_allimedia-leads')).toBeVisible();
    await page.goto('/wp-admin/admin.php?page=allimedia-leads-settings');
    await expect(page.locator('select[name="allimedia_leads_options[mode]"]')).toHaveValue('manual');
    await expect(page.locator('input[name="allimedia_leads_options[form_enabled]"]')).toBeChecked();
    await page.screenshot({ path: '.artifacts/manual-test/settings-upgrade.png', fullPage: true });
});

test('Veřejný formulář, Mailpit, jednorázové ověření a mobilní UX', async ({ page, request }) => {
    if (process.env.MANUAL_UI_STAGE === 'delivery') test.skip();
    const foreign = [];
    page.on('request', (req) => { const url = new URL(req.url()); if (['http:', 'https:'].includes(url.protocol) && url.origin !== 'http://wordpress') foreign.push(req.url()); });
    await page.goto(formUrl);
    const root = page.locator('.allimedia-audit');
    await expect(root.getByRole('heading', { name: 'Bezplatný audit webu' })).toBeVisible();
    await expect(root.locator('input[name=marketing]')).not.toBeChecked();
    await expect(root.locator('input[name=packages]:checked')).toHaveCount(3);
    await expect(root.locator('img')).toHaveJSProperty('naturalWidth', 1400);
    await page.setViewportSize({ width: 360, height: 800 });
    const width = await root.evaluate((el) => ({ right: el.getBoundingClientRect().right, viewport: innerWidth }));
    expect(width.right).toBeLessThanOrEqual(width.viewport + 1);
    await page.screenshot({ path: '.artifacts/manual-test/form-mobile.png', fullPage: true });
    const axe = await new AxeBuilder({ page }).include('.allimedia-audit').analyze();
    expect(axe.violations).toEqual([]);
    await root.locator('input[name=url]').fill(process.env.MANUAL_LIVE_TEST === '1' ? 'live.example.com' : 'ui.example.com');
    await root.locator('input[name=email]').fill('ui@example.test');
    const submit = root.getByRole('button', { name: 'Požádat o bezplatný audit' });
    await expect(submit).toBeEnabled();
    await submit.click();
    await expect(root.getByRole('status')).toContainText('ověřovací e-mail');
    let mail;
    await expect.poll(async () => {
        const messages = await (await request.get('http://mailpit:8025/api/v1/messages')).json();
        mail = messages.messages.find((item) => item.To.some((to) => to.Address === 'ui@example.test'));
        return Boolean(mail);
    }).toBe(true);
    const body = await (await request.get(`http://mailpit:8025/api/v1/message/${mail.ID}`)).json();
    const token = body.Text.match(/#allimedia-verify=([a-f0-9]{64})/)[1];
    await page.goto(formUrl + '#allimedia-verify=' + token);
    await expect(root.getByRole('button', { name: 'Potvrdit e-mail' })).toBeVisible();
    expect(page.url()).not.toContain(token);
    await expect(root.getByRole('status')).not.toContainText('E-mail je ověřený');
    await root.getByRole('button', { name: 'Potvrdit e-mail' }).click();
    await expect(root.getByRole('status')).toContainText('čeká na ruční zpracování');
    await root.getByRole('button', { name: 'Potvrdit e-mail' }).click();
    await expect(root.getByRole('status')).toContainText('nelze potvrdit');
    expect(foreign).toEqual([]);
});

test('Skutečné HTTP CSRF, origin, honeypot a validace bez API', async ({ page }) => {
    if (process.env.MANUAL_UI_STAGE === 'delivery') test.skip();
    await page.goto(formUrl);
    const result = await page.evaluate(async () => {
        const base = document.querySelector('.allimedia-audit').dataset.endpoint;
        const headers = { 'Content-Type': 'application/json', 'X-Allimedia-Form': '1' };
        const challenge = await (await fetch(base + 'challenge', { headers, credentials: 'same-origin' })).json();
        await new Promise((resolve) => setTimeout(resolve, 3100));
        const data = { ...challenge, url: 'safe.example.com', email: 'safe@example.test', packages: ['seo'], website: '' };
        const send = async (input) => (await fetch(base + 'request', { method: 'POST', headers, credentials: 'same-origin', body: JSON.stringify(input) })).status;
        return { csrf: await send({}), honey: await send({ ...data, website: 'spam' }), invalid: await send({ ...data, url: 'https://127.0.0.1' }), oversized: await send({ ...data, email: 'x'.repeat(5000) }) };
    });
    expect(result).toEqual({ csrf: 403, honey: 403, invalid: 422, oversized: 403 });
});

test('Manifest, skutečný privátní PDF upload a ruční doručení', async ({ page }) => {
    if (process.env.MANUAL_UI_STAGE !== 'delivery') test.skip();
    const id = readFileSync('.artifacts/manual-test/result-id.txt', 'utf8').trim();
    await page.goto('/wp-login.php');
    // Odložený autofocus WordPressu může mezi fill operacemi přesměrovat vstup.
    await page.evaluate(() => {
        document.querySelector('#user_login').value = 'manual';
        document.querySelector('#user_pass').value = 'Fixture-Only-Manual-10C!';
    });
    await Promise.all([page.waitForURL(/\/wp-admin\//), page.locator('#wp-submit').click()]);
    await page.goto('/wp-admin/admin.php?page=allimedia-leads-contact&id=' + id);
    await expect(page.getByRole('heading', { name: process.env.MANUAL_LIVE_TEST === '1' ? 'live.example.com' : 'ukazka.example.com' })).toBeVisible();
    await page.locator('input[name=pdf]').setInputFiles('.artifacts/manual-test/report.pdf');
    await page.getByRole('button', { name: 'Přiložit PDF' }).click();
    await expect(page.getByRole('button', { name: 'Stáhnout soukromé PDF pro ruční předání' })).toBeVisible();
    const downloadEvent = page.waitForEvent('download');
    await page.getByRole('button', { name: 'Stáhnout soukromé PDF pro ruční předání' }).click();
    const download = await downloadEvent;
    expect(await download.failure()).toBeNull();
    await page.selectOption('#manual-state', 'ready_delivery');
    await page.getByRole('button', { name: 'Uložit změny' }).click();
    await page.selectOption('#manual-state', 'sent');
    await page.locator('input[name=confirm_delivery]').check();
    await page.getByRole('button', { name: 'Uložit změny' }).click();
    await expect(page.locator('body')).toContainText('Ručně potvrzené předání');
    await page.selectOption('#manual-state', 'completed');
    await page.locator('input[name=confirm_delivery]').check();
    await page.getByRole('button', { name: 'Uložit změny' }).click();
    await page.screenshot({ path: '.artifacts/manual-test/delivery-desktop.png', fullPage: true });
    await page.setViewportSize({ width: 375, height: 812 });
    await page.goto('/wp-admin/admin.php?page=allimedia-leads-contacts');
    const dimensions = await page.evaluate(() => ({ width: document.documentElement.clientWidth, scroll: document.documentElement.scrollWidth }));
    expect(dimensions.scroll).toBeLessThanOrEqual(dimensions.width + 1);
    await page.screenshot({ path: '.artifacts/manual-test/admin-mobile.png', fullPage: true });
    const preview = await page.context().newPage();
    await preview.setViewportSize({ width: 794, height: 1123 });
    await preview.setContent(readFileSync('.artifacts/manual-test/report.html', 'utf8'));
    await preview.evaluate(async () => {
        await document.fonts.load('14px Inter', 'Žluťoučký kůň');
        await document.fonts.load('700 14px "Plus Jakarta Sans"', 'Žluťoučký kůň');
        await document.fonts.ready;
    });
    const branding = await preview.evaluate(() => ({
        brand: getComputedStyle(document.documentElement).getPropertyValue('--brand').trim(),
        dark: getComputedStyle(document.documentElement).getPropertyValue('--brand-dark').trim(),
        logo: [document.querySelector('.cover img').naturalWidth, document.querySelector('.cover img').naturalHeight],
        fonts: document.fonts.check('14px Inter') && document.fonts.check('700 14px "Plus Jakarta Sans"'),
    }));
    expect(branding).toEqual({ brand: '#B1D235', dark: '#95B11F', logo: [1400, 400], fonts: true });
    await expect(preview.getByRole('heading', { name: 'Klientské shrnutí vlastníka' })).toBeVisible();
    await expect(preview.getByRole('heading', { name: 'Co funguje dobře' })).toBeVisible();
    await preview.screenshot({ path: '.artifacts/manual-test/report-preview.png' });
    await preview.close();
});

test('Anonymní návštěvník nemůže stáhnout soukromé PDF ani použít veřejný token', async ({ request }) => {
    if (process.env.MANUAL_UI_STAGE !== 'delivery') test.skip();
    const id = readFileSync('.artifacts/manual-test/result-id.txt', 'utf8').trim();
    const response = await request.post('/wp-admin/admin-post.php', { form: { action: 'allimedia_manual', operation: 'download', id }, maxRedirects: 0 });
    expect(response.status()).toBeGreaterThanOrEqual(400);
    const publicPdf = await request.get('/wp-content/uploads/' + id + '.pdf');
    expect(publicPdf.headers()['content-type']).not.toContain('application/pdf');
    expect((await publicPdf.body()).subarray(0, 5).toString()).not.toBe('%PDF-');
    const privatePdf = await request.get('/private/' + id + '.pdf');
    expect(privatePdf.headers()['content-type']).not.toContain('application/pdf');
    expect((await privatePdf.body()).subarray(0, 5).toString()).not.toBe('%PDF-');
});
