import assert from 'node:assert/strict';
import { test } from 'node:test';

const util = '../../src/Resources/app/administration/src/module/fib-audit-trail/util';
const { latestCriteria } = await import(`${util}/entry-filters.js`);
const { userText } = await import(`${util}/entry-format.js`);
const { startPolling } = await import(`${util}/polling.js`);

class Criteria {
    static sort = (field, order) => ({ field, order });

    static not = (operator, queries) => ({ not: queries });

    static equalsAny = (field, values) => ({ field, values });

    filters = [];

    grouping = [];

    sortings = [];

    constructor(page, limit) {
        Object.assign(this, { page, limit });
    }

    addFilter(filter) {
        this.filters.push(filter);
    }

    addGrouping(field) {
        this.grouping.push(field);
    }

    addSorting(sorting) {
        this.sortings.push(sorting);
    }

    setTotalCountMode(mode) {
        this.totalCountMode = mode;
    }
}

function fakeBrowser() {
    const doc = {
        hidden: false,
        listeners: [],
        addEventListener: (name, listener) => doc.listeners.push(listener),
        removeEventListener: (name, listener) => doc.listeners.splice(doc.listeners.indexOf(listener), 1),
    };
    const timers = {
        callbacks: new Map(),
        setInterval: (callback, interval) => {
            timers.callbacks.set(interval, callback);

            return interval;
        },
        clearInterval: (id) => timers.callbacks.delete(id),
    };

    return { doc, timers };
}

test('the card asks for the newest operations without logins, one row each, and counts nothing', () => {
    const criteria = latestCriteria(Criteria, 5);

    assert.deepEqual([criteria.page, criteria.limit, criteria.totalCountMode], [1, 5, 0]);
    assert.deepEqual(criteria.filters, [{ not: [{ field: 'action', values: ['login', 'login_failed'] }] }]);
    assert.deepEqual(criteria.grouping, ['operationId', 'rootEntityName', 'rootEntityId']);
    assert.deepEqual(criteria.sortings, [{ field: 'createdAt', order: 'DESC' }]);
});

test('an entry names its user, an integration or nobody', () => {
    const translate = (key) => `<${key}>`;

    assert.equal(userText({ userName: 'admin' }, translate), 'admin');
    assert.equal(userText({ integrationId: 'i', userName: 'ignored' }, translate), '<integration>');
    assert.equal(userText({}, translate), '<noUser>');
});

test('polling loads on every interval while the tab is visible', () => {
    const { doc, timers } = fakeBrowser();
    let loads = 0;

    startPolling(() => { loads += 1; }, 60_000, doc, timers);
    const tick = timers.callbacks.get(60_000);

    tick();
    tick();
    assert.equal(loads, 2);

    doc.hidden = true;
    tick();
    assert.equal(loads, 2);
});

test('polling loads at once when the tab becomes visible again, and stops for good', () => {
    const { doc, timers } = fakeBrowser();
    let loads = 0;
    const stop = startPolling(() => { loads += 1; }, 60_000, doc, timers);

    doc.hidden = true;
    doc.listeners[0]();
    assert.equal(loads, 0);

    doc.hidden = false;
    doc.listeners[0]();
    assert.equal(loads, 1);

    stop();
    assert.equal(timers.callbacks.size, 0);
    assert.equal(doc.listeners.length, 0);
});
