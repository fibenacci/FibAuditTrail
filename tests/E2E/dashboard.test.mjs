import { expect, test } from '@playwright/test';
import { adminApi, productNumber } from './support/shop.mjs';

const SETTINGS = '/_action/fib-audit-trail/settings';
const card = (page) => page.locator('.fib-audit-trail-dashboard-card');

let api;
let before;
const products = [];

test.beforeAll(async () => {
    api = await adminApi();
    before = (await api.call('GET', SETTINGS)).showDashboardCard;
});

test.afterAll(async () => {
    await api.call('POST', SETTINGS, { showDashboardCard: before });

    for (const id of products) {
        await api.call('DELETE', `/product/${id}`).catch(() => {});
    }
});

test('the dashboard lists the newest change and leads to the history of its record', async ({ page }) => {
    await api.call('POST', SETTINGS, { showDashboardCard: true });
    const id = await api.createProduct(`E2E dashboard ${Date.now()}`);
    products.push(id);

    // More operations than the card has rows, whatever a fresh shop holds.
    for (let stock = 11; stock <= 15; stock += 1) {
        await api.call('PATCH', `/product/${id}`, { stock });
    }

    await page.goto('/admin#/sw/dashboard/index');

    const newest = card(page).locator('.fib-audit-trail-dashboard-card__row').first();
    await expect(newest).toContainText('admin');
    await expect(newest).toContainText('product');
    await expect(card(page).locator('.fib-audit-trail-dashboard-card__row')).toHaveCount(5);
    await expect(card(page).locator('.fib-audit-trail-dashboard-card__all')).toBeVisible();

    await newest.getByRole('link', { name: productNumber(id) }).click();

    await expect(page.locator('.fib-audit-trail-entries__record-filter-caption')).toContainText(productNumber(id));
    await expect(page.locator('.fib-audit-trail-entries__row')).toHaveCount(6);
});

test('the dashboard has no card once it is switched off', async ({ page }) => {
    await api.call('POST', SETTINGS, { showDashboardCard: false });

    const settings = page.waitForResponse((response) => response.url().endsWith(SETTINGS));
    await page.goto('/admin#/sw/dashboard/index');
    await settings;

    await expect(page.locator('.sw-dashboard-index__welcome-title')).toBeVisible();
    await expect(card(page)).toHaveCount(0);
});
