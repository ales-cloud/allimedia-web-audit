import { defineConfig } from '@playwright/test';
export default defineConfig({
  testDir: '.', testMatch: 'ui.spec.mjs', workers: 1, timeout: 40000,
  outputDir: '../../../storage/app/leads-ui',
  use: { baseURL: process.env.BASE_URL, browserName: 'chromium', locale: 'cs-CZ', screenshot: 'only-on-failure' },
  projects: [{ name: 'desktop', use: { viewport: { width: 1440, height: 1000 } } },
    { name: 'mobile', use: { viewport: { width: 390, height: 844 } } }],
});
