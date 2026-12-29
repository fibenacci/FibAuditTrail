import assert from 'node:assert/strict';
import { registerHooks } from 'node:module';
import { test } from 'node:test';

// The component is loaded as webpack would: templates and styles are empty, imports have no extension.
registerHooks({
    resolve(specifier, context, next) {
        if (/\.(twig|scss)$/.test(specifier)) {
            return { url: 'data:text/javascript,export default ""', shortCircuit: true };
        }

        return next(/^\..*\/[\w-]+$/.test(specifier) ? `${specifier}.js` : specifier, context);
    },
});

class Criteria {
    static equals = () => ({});

    static equalsAny = () => ({});

    static terms = () => ({});

    static sort = () => ({});

    constructor(page, limit) {
        Object.assign(this, { page, limit, totalCountMode: 1, grouping: [] });
    }

    setTotalCountMode(mode) {
        this.totalCountMode = mode;
    }

    addGrouping(field) {
        this.grouping.push(field);
    }

    addFilter() {}

    addSorting() {}

    addAggregation() {}
}

let component;
globalThis.Shopware = {
    Component: { register: (name, options) => { component = options; } },
    Mixin: { getByName: () => ({}) },
    Data: { Criteria },
    State: { get: () => ({ currentUser: { id: 'me' } }) },
};

const page = '../../src/Resources/app/administration/src/module/fib-audit-trail/page/fib-audit-trail-entries';
const pagination = await import(`${page}/../../util/pagination.js`);
await import(`${page}/index.js`);

const entry = { operationId: 'op', rootEntityName: 'product', rootEntityId: 'p', action: 'updated' };

function result(entries, total = entries.length) {
    return Object.assign([...entries], { total, aggregations: {} });
}

/** The component without Vue: its data, methods and computed values, and the listing mixin's page change. */
function mount(search) {
    const view = {
        ...component.methods,
        ...component.data.call({ $route: { query: {} } }),
        page: 1,
        sent: [],
        errors: [],
        repositoryFactory: {
            create: () => ({
                search: async (criteria) => {
                    view.sent.push(criteria);

                    return search(criteria);
                },
            }),
        },
        onPageChange({ page: number, limit }) {
            Object.assign(view, { page: number, limit });
            view.loading = view.getList();
        },
        createNotificationError: (error) => view.errors.push(error),
        $tc: (key) => key,
        $nextTick: async () => {},
        $refs: {},
    };

    Object.entries(component.computed).forEach(([name, get]) => {
        Object.defineProperty(view, name, { get: () => get.call(view) });
    });

    return view;
}

const settled = () => new Promise((resolve) => { setImmediate(resolve); });

test('another page follows only when more than one page is counted', () => {
    assert.equal(pagination.hasNextPage(26, 25), true);
    assert.equal(pagination.hasNextPage(25, 25), false);
    assert.equal(pagination.hasNextPage(0, 25), false);
    assert.equal(pagination.fallbackPage(3, 0), 1);
    assert.equal(pagination.fallbackPage(1, 0), null);
    assert.equal(pagination.fallbackPage(3, 1), null);
});

test('only the grouped list counts ahead, the summaries count nothing and a detail list counts exactly', async () => {
    const view = mount(() => result([entry], 26));

    await view.getList();
    await view.toggleRow(entry);

    assert.deepEqual(view.sent.map((criteria) => criteria.totalCountMode), [2, 0, 1]);
    assert.equal(view.hasNext, true);
});

test('paging keeps the size, and another size starts on page 1', async () => {
    const view = mount(() => result([entry]));

    view.goToPage(3);
    await view.loading;
    assert.deepEqual([view.sent[0].page, view.sent[0].limit], [3, 25]);

    view.setPageSize('50');
    await view.loading;
    assert.deepEqual([view.page, view.limit], [1, 50]);
});

test('a page past the end goes back to page 1, an empty first page stays', async () => {
    const view = mount((criteria) => result(criteria.page === 1 ? [entry] : []));
    view.page = 4;

    await view.getList();
    await settled();

    assert.equal(view.page, 1);
    assert.equal(view.entries.length, 1);
    assert.equal(view.isLoading, false);

    const empty = mount(() => result([]));
    await empty.getList();

    assert.equal(empty.sent.length, 1);
    assert.equal(empty.hasNext, false);
});

test('a late answer does not replace a newer one', async () => {
    const answers = [];
    const view = mount((criteria) => (criteria.grouping.length
        ? new Promise((resolve) => { answers.push(resolve); })
        : result([])));

    view.page = 2;
    const late = view.getList();
    view.page = 3;
    const current = view.getList();

    answers[1](result([entry]));
    await current;
    answers[0](result([]));
    await late;

    assert.equal(view.page, 3);
    assert.equal(view.entries.length, 1);
});

test('only a changed filter goes back to page 1', () => {
    const view = mount(() => result([]));
    view.page = 3;

    view.setFilter('userId', null);
    view.setFilter('entityId', '');
    assert.equal(view.page, 3);
    assert.equal(view.sent.length, 0);

    view.setFilter('userId', 'me');
    assert.equal(view.page, 1);
});

test('the users are loaded on the first opening, once, and fill the open list', async () => {
    const view = mount(() => ({ aggregations: { users: { buckets: [{ key: 'u1' }] } } }));
    let refills = 0;
    view.$refs.userFilter = { isExpanded: true, search: () => { refills += 1; } };

    await view.onUserFilterToggle(false);
    assert.equal(view.sent.length, 0);

    const first = view.onUserFilterToggle(true);
    assert.equal(view.usersLoading, true);
    await Promise.all([first, view.onUserFilterToggle(true)]);
    await view.onUserFilterToggle(true);

    assert.equal(view.sent.length, 1);
    assert.equal(refills, 1);
    assert.equal(view.usersLoading, false);
    assert.deepEqual(view.users, [{ value: 'u1', label: 'u1' }]);
});

test('a failed user load is reported and tried again', async () => {
    let fail = true;
    const view = mount(() => {
        if (fail) {
            throw Object.assign(new Error('down'), { response: { status: 500 } });
        }

        return { aggregations: {} };
    });

    await view.onUserFilterToggle(true);
    assert.equal(view.errors.length, 1);
    assert.equal(view.usersLoading, false);

    fail = false;
    await view.onUserFilterToggle(true);
    assert.equal(view.usersLoaded, true);
});
