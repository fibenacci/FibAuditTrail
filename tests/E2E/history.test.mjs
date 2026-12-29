import { expect, test } from '@playwright/test';
import { adminApi, productNumber } from './support/shop.mjs';

let api;
const created = [];

test.beforeAll(async () => {
    api = await adminApi();
});

test.afterAll(async () => {
    for (const path of created) {
        await api.call('DELETE', path).catch(() => {});
    }
});

async function expectHistoryOf(page, entity, label) {
    await page.locator(`.fib-audit-trail-history-button--${entity}`).click();

    await expect(page).toHaveURL(/fib\/audit\/trail\/index\/entries/);
    await expect(page.locator('.fib-audit-trail-entries__record-filter-caption')).toContainText(label);
    await expect(page.locator('.fib-audit-trail-entries__row')).toHaveCount(1);
    await expect(page.locator('.fib-audit-trail-entries__label')).toHaveText(label);
}

test('the product detail page opens the history of that product', async ({ page }) => {
    const id = await api.createProduct(`E2E history ${Date.now()}`);
    created.push(`/product/${id}`);

    await page.goto(`/admin#/sw/product/detail/${id}/base`);
    await expectHistoryOf(page, 'product', productNumber(id));

    await page.locator('.fib-audit-trail-entries__record-filter-remove').click();
    await expect(page.locator('.fib-audit-trail-entries__record-filter')).toHaveCount(0);
});

test('the category detail page opens the history of that category', async ({ page }) => {
    const name = `E2E history category ${Date.now()}`;
    const id = await api.createCategory(name);
    created.push(`/category/${id}`);

    await page.goto(`/admin#/sw/category/index/${id}/base`);
    await expectHistoryOf(page, 'category', name);
});
