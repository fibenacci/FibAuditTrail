import { expect, test as setup } from '@playwright/test';
import { adminApi, password, user } from './support/shop.mjs';

setup('log in to the administration', async ({ page }, testInfo) => {
    await (await adminApi()).declineDataSharing();

    await page.goto('/admin#/login');
    await page.locator('.sw-login input:not([type="password"])').first().fill(user);
    await page.locator('.sw-login input[type="password"]').fill(password);
    await page.keyboard.press('Enter');

    await expect(page.locator('.sw-admin-menu')).toBeVisible();
    await page.context().storageState({ path: testInfo.project.use.session });
});
