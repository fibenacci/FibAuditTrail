import { expect, test } from '@playwright/test';
import { adminApi, entriesPath } from './support/shop.mjs';

const KEY = 'FibAuditTrail.config.retentionDays';

let api;
let before;

test.beforeAll(async () => {
    api = await adminApi();
    before = (await api.call('GET', '/_action/system-config?domain=FibAuditTrail.config'))[KEY];
});

test.afterAll(async () => {
    await api.call('POST', '/_action/system-config', { [KEY]: before });
});

test('a saved retention period is kept and shows up in the trail', async ({ page }) => {
    const days = before === 123 ? '124' : '123';

    await page.goto('/admin#/fib/audit/trail/index/settings');

    const retention = page.locator('.fib-audit-trail-settings__retention-days input');
    await expect(retention).toHaveValue(String(before));
    await retention.fill(days);
    await retention.blur();
    const saved = page.waitForResponse((response) => response.url().endsWith('/_action/fib-audit-trail/settings')
        && response.request().method() === 'POST');
    await page.locator('.fib-audit-trail-settings__save').click();
    expect((await saved).ok()).toBe(true);

    await page.reload();
    await expect(retention).toHaveValue(days);

    await page.goto(entriesPath());
    const search = page.locator('.fib-audit-trail-entries__search input');
    await search.fill(KEY);
    await search.press('Enter');

    const newest = page.locator('.fib-audit-trail-entries__row').first();
    await expect(newest.locator('.fib-audit-trail-entries__label')).toHaveText(KEY);
    await newest.locator('.fib-audit-trail-entries__toggle').click();
    await expect(page.locator('.fib-audit-trail-changes__new').first()).toHaveText(days);
});
