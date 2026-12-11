import { test, expect } from '@playwright/test';

test('Místní přehled, bezpečné poznámky a oprávnění', async ({ page }) => {
  await page.goto('/wp-login.php');
  await page.locator('#user_login').fill('phase9');
  await page.locator('#user_pass').fill('Fixture-Only-Password-9!');
  await page.locator('#wp-submit').click();
  await page.goto('/wp-admin/admin.php?page=allimedia-leads-contacts');
  await expect(page.getByRole('heading', { name: 'Allimedia Leads', exact: true })).toBeVisible();
  await expect(page.getByRole('link', { name: 'example.test', exact: true })).toBeVisible();
  expect(await page.locator('.allimedia-leads__header img').evaluate(img => img.complete && img.naturalWidth > 0)).toBe(true);
  await page.getByRole('link', { name: 'example.test', exact: true }).click();
  await page.locator('#notes').fill('<script>alert(1)</script> Ověřená poznámka');
  await page.getByRole('button', { name: 'Uložit obchodní údaje' }).click();
  await page.getByRole('link', { name: 'example.test', exact: true }).click();
  await expect(page.locator('#notes')).not.toHaveValue(/<script>/);
  await expect(page.locator('#notes')).toHaveValue(/Ověřená poznámka/);
  await page.screenshot({ path: `storage/app/leads-ui/${test.info().project.name}.png`, fullPage: true });
  expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
  const denied = await page.request.post('/wp-admin/admin-post.php', { form: { action: 'allimedia_leads_save', id: 'invalid', notes: 'CSRF' } });
  expect(denied.status()).toBe(403);
});
