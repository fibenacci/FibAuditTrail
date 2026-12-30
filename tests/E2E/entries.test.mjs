import { expect, test } from '@playwright/test';
import { adminApi, entriesPath, productNumber } from './support/shop.mjs';

const rows = (page) => page.locator('.fib-audit-trail-entries__row');
const pager = (page, part) => page.locator(`.fib-audit-trail-entries__pagination-${part}`);

let api;
const products = [];

async function product(name) {
    const id = await api.createProduct(`${name} ${Date.now()}`);
    products.push(id);

    return id;
}

test.beforeAll(async () => {
    api = await adminApi();
});

test.afterAll(async () => {
    for (const id of products) {
        await api.call('DELETE', `/product/${id}`).catch(() => {});
    }
});

test('lists the newest change first and shows its fields when expanded', async ({ page }) => {
    const id = await product('E2E list');
    await api.call('PATCH', `/product/${id}`, { stock: 7 });

    await page.goto(entriesPath({ rootEntityName: 'product', rootEntityId: id }));

    await expect(rows(page)).toHaveCount(2);

    const update = rows(page).first();
    await expect(update.locator('.fib-audit-trail-entries__user')).toContainText('admin');
    await expect(update.locator('.fib-audit-trail-entries__label')).toHaveText(productNumber(id));
    await expect(update.locator('.fib-audit-trail-entries__count')).toHaveText('1');

    const toggle = update.locator('.fib-audit-trail-entries__toggle');
    await expect(toggle).toHaveAttribute('aria-label', /^[^:]+ 1: /);
    await expect(rows(page).nth(1).locator('.fib-audit-trail-entries__toggle')).toHaveAttribute('aria-label', /^[^:]+ 2: /);

    await toggle.click();
    await expect(toggle).toHaveAttribute('aria-expanded', 'true');

    const stock = page.locator('.fib-audit-trail-changes__row', { has: page.locator('th', { hasText: /^\s*stock\s*$/ }) });
    await expect(stock.locator('.fib-audit-trail-changes__old')).toHaveText('10');
    await expect(stock.locator('.fib-audit-trail-changes__new')).toHaveText('7');
});

test('pages with Previous and Next, without a total, and a new page size starts at page 1', async ({ page }) => {
    const id = await product('E2E paging');

    for (let stock = 11; stock <= 21; stock += 1) {
        await api.call('PATCH', `/product/${id}`, { stock });
    }

    await page.goto(entriesPath({ rootEntityName: 'product', rootEntityId: id }));

    await expect(rows(page)).toHaveCount(12);
    await expect(pager(page, 'prev')).toBeDisabled();
    await expect(pager(page, 'next')).toBeDisabled();
    await expect(page.locator('.sw-pagination')).toHaveCount(0);

    const size = pager(page, 'limit').locator('select');
    await size.selectOption('10');
    await expect(rows(page)).toHaveCount(10);
    await expect(pager(page, 'page')).toHaveText(/^\D*1\D*$/);
    await expect(pager(page, 'prev')).toBeDisabled();

    await pager(page, 'next').click();
    await expect(rows(page)).toHaveCount(2);
    await expect(pager(page, 'page')).toHaveText(/^\D*2\D*$/);
    await expect(pager(page, 'next')).toBeDisabled();

    await pager(page, 'prev').click();
    await expect(rows(page)).toHaveCount(10);
    await expect(pager(page, 'page')).toHaveText(/^\D*1\D*$/);

    await pager(page, 'next').click();
    await expect(rows(page)).toHaveCount(2);
    await size.selectOption('25');
    await expect(rows(page)).toHaveCount(12);
    await expect(pager(page, 'page')).toHaveText(/^\D*1\D*$/);
});

test('filters by entity ID and loads the users when their filter opens', async ({ page }) => {
    const id = await product('E2E filter');

    await page.goto(entriesPath());

    const entityId = page.locator('.fib-audit-trail-entries__filter-entity-id input');
    await entityId.fill(id);
    await entityId.blur();

    await expect(rows(page)).toHaveCount(1);
    await expect(rows(page).locator('.fib-audit-trail-entries__label')).toHaveText(productNumber(id));

    await page.locator('.fib-audit-trail-entries__filter-user .sw-select__selection').click();
    await expect(page.locator('.sw-select-result', { hasText: 'admin' })).toBeVisible();
});

test('search finds an entry by its label', async ({ page }) => {
    const id = await product('E2E search');

    await page.goto(entriesPath());

    const search = page.locator('.fib-audit-trail-entries__search input');
    await search.fill(productNumber(id));
    await search.press('Enter');

    await expect(rows(page)).toHaveCount(1);
    await expect(rows(page).locator('.fib-audit-trail-entries__label')).toHaveText(productNumber(id));
});

test('the deletions quick filter keeps only the delete and combines with the record filter', async ({ page }) => {
    const id = await api.createProduct(`E2E delete ${Date.now()}`);
    await api.call('DELETE', `/product/${id}`);

    await page.goto(entriesPath({ rootEntityName: 'product', rootEntityId: id }));
    await expect(rows(page)).toHaveCount(2);

    const deletions = page.locator('.fib-audit-trail-entries__quick-filter--deletions');
    await expect(deletions).toHaveAttribute('aria-pressed', 'false');

    await deletions.click();
    await expect(deletions).toHaveAttribute('aria-pressed', 'true');
    await expect(rows(page)).toHaveCount(1);

    await deletions.click();
    await expect(rows(page)).toHaveCount(2);
});

test('a period quick filter replaces the other period', async ({ page }) => {
    const id = await product('E2E period');
    const period = (name) => page.locator(`.fib-audit-trail-entries__quick-filter--${name}`);

    await page.goto(entriesPath({ rootEntityName: 'product', rootEntityId: id }));
    await expect(rows(page)).toHaveCount(1);

    await period('last7Days').click();
    await expect(period('last7Days')).toHaveAttribute('aria-pressed', 'true');
    await expect(rows(page)).toHaveCount(1);

    await period('today').click();
    await expect(period('today')).toHaveAttribute('aria-pressed', 'true');
    await expect(period('last7Days')).toHaveAttribute('aria-pressed', 'false');
    await expect(rows(page)).toHaveCount(1);
});
