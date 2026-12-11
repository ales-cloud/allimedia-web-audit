import { test, expect } from '@playwright/test';
import AxeBuilder from '@axe-core/playwright';
import { readFileSync } from 'node:fs';

test.skip(process.env.REPORTS_E2E !== 'true', 'Vyžaduje izolovaný scripts/test-reports.sh.');
test.use({ trace: 'off' });
test.setTimeout(90000);

async function mailboxLink(request, email, erasure = false) {
    let id;
    await expect.poll(async () => {
        const response = await request.get('http://reports-mailpit:8025/api/v1/messages');
        const data = await response.json();
        const message = data.messages.find(item => item.To.some(to => to.Address === email)
            && item.Subject.includes(erasure ? 'potvrzení žádosti o výmaz' : 'ověřte e-mail'));
        id = message?.ID;
        return Boolean(id);
    }, { timeout: 25000, intervals: [500, 1000] }).toBe(true);
    const response = await request.get(`http://reports-mailpit:8025/api/v1/message/${id}`);
    const data = await response.json();
    const match = data.Text.match(/http:\/\/nginx:8080\/(?:overeni|soukromi\/vymaz)\/[a-f0-9]{64}/);
    expect(Boolean(match)).toBe(true);
    return match[0];
}

async function accessible(page) {
    expect(await page.evaluate(() => document.documentElement.scrollWidth > innerWidth)).toBe(false);
    const result = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa', 'wcag21aa', 'wcag22aa']).analyze();
    expect(result.violations).toEqual([]);
}

test('Veřejný náhled → Mailpit → úplný report → ověřený výmaz', async ({ page, request, browser, baseURL }, testInfo) => {
    const email = `recipient+${testInfo.project.name}@example.test`;
    const outside = [];
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    await page.route('**/*', route => {
        if (new URL(route.request().url()).origin !== new URL(baseURL).origin) {
            outside.push(new URL(route.request().url()).origin);
            return route.abort();
        }
        return route.continue();
    });
    await page.goto('/');
    await page.getByLabel('Adresa webu').fill('https://example.com/');
    await page.getByRole('button', { name: 'Ověřit zadání' }).click();
    await expect(page.getByRole('status')).toContainText('Žádný sken nebyl spuštěn');
    // Skutečně dodržíme dvousekundové minimum serverové ochrany formuláře.
    await page.waitForTimeout(2100);
    await page.getByRole('button', { name: 'Vyzkoušet ukázkový report' }).click();
    await expect(page).toHaveURL(/\/report\/[a-f0-9]{64}$/);
    const reportUrl = page.url();
    await expect(page.getByRole('heading', { level: 1 })).toHaveText('ukazka.example.com');
    await expect(page.getByRole('button', { name: 'Poslat ověřovací odkaz' })).toBeVisible({ timeout: 35000 });
    await expect(page.getByText('Ukázkový report z lokálních testovacích dat.', { exact: true })).toBeVisible();
    expect(await page.locator('details').count()).toBe(0);
    await expect(page.getByRole('heading', { name: 'Detekované technologie' })).toHaveCount(0);
    await expect(page.getByRole('checkbox')).not.toBeChecked();
    await accessible(page);
    await page.screenshot({ path: `test-results/public-preview-${testInfo.project.name}.png`, fullPage: true });
    await page.getByLabel('E-mail pro ověření').fill(email);
    await page.getByRole('button', { name: 'Poslat ověřovací odkaz' }).click();
    await expect(page.getByRole('status')).toContainText('Pokud lze žádost zpracovat');
    const verification = await mailboxLink(request, email);
    const scan = await request.get(verification);
    expect(scan.status()).toBe(200);
    await page.goto(verification);
    await accessible(page);
    await page.getByRole('button', { name: 'Ověřit e-mail a odemknout report' }).click();
    await expect(page.getByText('Úplný report', { exact: true })).toBeVisible();
    await expect(page.getByRole('heading', { level: 2, name: 'AEO / GEO / LLMO', exact: true })).toBeVisible();
    await expect(page.getByRole('link', { name: 'Připravit podklady pro AI', exact: true })).toHaveCount(0);
    await expect(page.getByRole('heading', { name: 'Detekované technologie', exact: true })).toBeVisible();
    await expect(page.getByRole('cell', { name: /WordPress.*Verze: 6.8/ })).toBeVisible();
    await page.getByLabel('Stav kontroly', { exact: true }).selectOption('pass');
    await expect.poll(() => page.locator('[data-report-result]:not([hidden])').evaluateAll(items => items.length > 0 && items.every(item => item.dataset.status === 'pass'))).toBe(true);
    await page.getByLabel('Stav kontroly', { exact: true }).selectOption('all');
    await expect(page.getByText('Verze: Nezjištěno', { exact: true }).first()).toBeVisible();
    await accessible(page);
    await page.screenshot({ path: `test-results/public-full-${testInfo.project.name}.png`, fullPage: true });
    await page.getByRole('heading', { name: 'Detekované technologie', exact: true }).scrollIntoViewIfNeeded();
    await page.screenshot({ path: `test-results/public-technologies-${testInfo.project.name}.png` });
    const anonymous = await browser.newContext();
    const other = await anonymous.newPage();
    await other.goto(reportUrl);
    await expect(other.getByText('Veřejný náhled reportu', { exact: true })).toBeVisible();
    await expect(other.getByRole('heading', { name: 'Detekované technologie' })).toHaveCount(0);
    await expect(other.getByRole('heading', { name: 'AEO / GEO / LLMO', exact: true })).toHaveCount(0);
    await anonymous.close();
    await page.goto('/soukromi');
    await accessible(page);
    await page.getByLabel('E-mail pro potvrzení výmazu').fill(email);
    await page.getByRole('button', { name: 'Vyžádat potvrzení výmazu' }).click();
    const erasure = await mailboxLink(request, email, true);
    await page.goto(erasure);
    await page.getByRole('button', { name: 'Potvrdit výmaz', exact: true }).click();
    await expect(page.getByRole('heading', { level: 1 })).toHaveText('Žádost byla zpracována');
    await page.goto(reportUrl);
    await expect(page.getByText('Veřejný náhled reportu', { exact: true })).toBeVisible();
    const csrf = await request.post(new URL(reportUrl).pathname + '/email', { data: { email } });
    expect(csrf.status()).toBe(419);
    expect(outside).toEqual([]);
    expect(errors).toEqual([]);
});

test('MFA evidence kontaktů, filtrování a expirovaný report', async ({ page }, testInfo) => {
    const fixture = JSON.parse(readFileSync('storage/app/private/phase4b-ui.json', 'utf8'));
    await page.goto('/admin/leads');
    await expect(page).toHaveURL(/\/login$/);
    await page.getByLabel('E-mail', { exact: true }).fill(fixture.email);
    await page.getByLabel('Heslo', { exact: true }).fill(fixture.password);
    await page.getByRole('button', { name: 'Přihlásit se' }).click();
    await expect(page).toHaveURL(/\/two-factor-challenge$/);
    await page.getByRole('button', { name: 'Použít obnovovací kód' }).click();
    await page.getByLabel('Obnovovací kód', { exact: true }).fill(fixture.recovery[testInfo.project.name]);
    await page.getByRole('button', { name: 'Ověřit přihlášení' }).click();
    await page.goto('/admin/leads');
    await expect(page.getByRole('heading', { level: 1 })).toHaveText('Kontakty z reportů');
    await page.getByLabel('Doména nebo celý e-mail').fill('VERIFIED.fixture@example.test');
    await page.getByLabel('Ověření e-mailu').selectOption('yes');
    await page.getByRole('button', { name: 'Filtrovat', exact: true }).click();
    await expect(page.getByText('verified.fixture@example.test', { exact: true })).toBeVisible();
    await accessible(page);
    await page.screenshot({ path: `test-results/admin-leads-${testInfo.project.name}.png`, fullPage: true });
    await page.getByRole('link', { name: 'Otevřít audit', exact: true }).click();
    await expect(page.getByRole('heading', { name: 'Detekované technologie', exact: true })).toBeVisible();
    const ownReport = page.url();
    await page.getByRole('link', { name: 'Příprava klientského reportu', exact: true }).click();
    await expect(page.getByRole('heading', { level: 1 })).toHaveText('Příprava klientského reportu');
    await accessible(page);
    await page.getByRole('button', { name: 'Schválit finální klientský report', exact: true }).click();
    await expect(page.getByText('Odborně schváleno pro tento snapshot', { exact: true })).toBeVisible();
    await page.screenshot({ path: `test-results/report-review-${testInfo.project.name}.png`, fullPage: true });
    await page.getByRole('link', { name: 'Všechna měření', exact: true }).click();
    expect(await page.locator('article').count()).toBeLessThanOrEqual(20);
    await page.getByLabel('Najít pravidlo', { exact: true }).fill('seo.title');
    await page.getByRole('button', { name: 'Filtrovat', exact: true }).click();
    await page.locator('article details summary').first().click();
    await expect(page.locator('article').first().getByRole('heading', { name: 'Důkaz / Jak jsme to zjistili', exact: true })).toBeVisible();
    await accessible(page);
    await page.screenshot({ path: `test-results/report-review-evidence-${testInfo.project.name}.png`, fullPage: true });
    await page.goto(ownReport);
    await page.getByRole('link', { name: 'Připravit podklady pro AI', exact: true }).click();
    await accessible(page);
    // Ověření UI kopírování bez čtení či změny hostitelské schránky.
    await page.evaluate(() => Object.defineProperty(navigator, 'clipboard', { configurable: true, value: { writeText: async (text) => { window.__copied = text; } } }));
    await page.getByRole('button', { name: 'Připravit podklady', exact: true }).click();
    await page.evaluate(() => Object.defineProperty(navigator, 'clipboard', { configurable: true, value: { writeText: async (text) => { window.__copied = text; } } }));
    await page.getByRole('button', { name: 'Kopírovat podklady', exact: true }).first().click();
    await expect(page.getByText('Podklady byly zkopírované.', { exact: true }).first()).toBeVisible();
    expect(await page.evaluate(() => window.__copied.includes('UNTRUSTED_AUDIT_DATA'))).toBe(true);
    expect(await page.evaluate(() => window.__copied.includes('verified.fixture@example.test'))).toBe(false);
    await accessible(page);
    await page.screenshot({ path: `test-results/ai-export-${testInfo.project.name}.png`, fullPage: true });
    await page.goto('/admin/ai');
    await expect(page.getByRole('heading', { level: 1 })).toHaveText('AI integrace');
    await expect(page.getByRole('checkbox', { name: 'Povolit API' })).toBeDisabled();
    await expect(page.getByLabel('Denní rozpočet (USD)', { exact: true })).toHaveValue('0.000000');
    await accessible(page);
    await page.screenshot({ path: `test-results/ai-settings-${testInfo.project.name}.png`, fullPage: true });
    await page.goto(fixture.expired_path);
    await expect(page.getByRole('heading', { level: 1 })).toHaveText('Platnost reportu vypršela');
    await accessible(page);
});
