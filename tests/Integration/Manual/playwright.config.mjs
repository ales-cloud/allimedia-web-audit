import { defineConfig } from '@playwright/test';
export default defineConfig({ testDir: '.', testMatch: 'ui.spec.mjs', workers: 1, timeout: 60000, use: { baseURL: 'http://wordpress', headless: true }, reporter: [['list']] });
