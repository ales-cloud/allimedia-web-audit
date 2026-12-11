import { defineConfig, devices } from '@playwright/test';

const baseURL = process.env.BASE_URL || 'http://localhost:8080';
if (!['nginx', 'localhost', '127.0.0.1'].includes(new URL(baseURL).hostname)) {
    throw new Error('UI testy smějí navštěvovat pouze lokální aplikaci.');
}

export default defineConfig({
    testDir: './tests/browser',
    fullyParallel: false,
    workers: 1,
    timeout: 30000,
    reporter: [['list'], ['html', { open: 'never' }]],
    use: { baseURL, trace: 'retain-on-failure' },
    projects: [
        { name: 'desktop', use: { ...devices['Desktop Chrome'], viewport: { width: 1440, height: 900 } } },
        { name: 'mobile', use: { ...devices['Desktop Chrome'], viewport: { width: 390, height: 844 } } },
    ],
});
