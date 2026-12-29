import { env } from 'node:process';
import { defineConfig } from '@playwright/test';
import { shopUrl } from './tests/E2E/support/shop.mjs';

const session = 'var/e2e/session.json';

export default defineConfig({
    testDir: 'tests/E2E',
    outputDir: 'var/e2e/results',
    // One shop and one trail: the tests seed their own records, but share the settings.
    workers: 1,
    forbidOnly: !!env.CI,
    retries: env.CI ? 1 : 0,
    reporter: [['list']],
    timeout: 60_000,
    use: {
        baseURL: shopUrl,
        trace: 'retain-on-failure',
    },
    projects: [
        { name: 'login', testMatch: 'login.setup.mjs', use: { session } },
        { name: 'administration', testMatch: '*.test.mjs', dependencies: ['login'], use: { storageState: session } },
    ],
});
