import assert from 'node:assert/strict';
import { test } from 'node:test';

const util = '../../src/Resources/app/administration/src/module/fib-audit-trail/util';
const { dayBoundary, startOfToday } = await import(`${util}/date.js`);
const filters = await import(`${util}/entry-filters.js`);
const { describeChanges } = await import(`${util}/entry-format.js`);
const { errorsByKey, selectOptions } = await import(`${util}/settings.js`);

const Criteria = {
    equals: (field, value) => ({ type: 'equals', field, value }),
    range: (field, parameters) => ({ type: 'range', field, parameters }),
    multi: (operator, queries) => ({ type: 'multi', operator, queries }),
};
const ID = 'a'.repeat(32);
const noDates = { from: null, to: null, today: null };

test('quick filters combine with each other and with the other filters', () => {
    const result = filters.buildFilters(
        { action: 'updated', userId: 'other', mine: true, deletions: true },
        { ...noDates, today: 'T' },
        'me',
        Criteria,
    );

    assert.deepEqual(result.map(({ field, value, parameters }) => [field, value ?? parameters]), [
        ['action', 'updated'],
        ['userId', 'other'],
        ['userId', 'me'],
        ['action', 'deleted'],
        ['createdAt', { gte: 'T' }],
    ]);
});

test('an entity ID matches the root ID only when it is a UUID', () => {
    const queries = (entityId) => filters.buildFilters({ entityId }, noDates, null, Criteria)[0].queries;

    assert.deepEqual(queries(ID.toUpperCase()).map((query) => query.field), ['entityId', 'rootEntityId']);
    assert.deepEqual(queries('a-b').map((query) => query.field), ['entityId']);
});

test('the deep link drops an invalid ID and needs a root entity', () => {
    assert.equal(filters.recordFromQuery({ rootEntityId: ID }), null);
    assert.deepEqual(filters.recordFromQuery({ rootEntityName: 'product', rootEntityId: 'x' }), {
        rootEntityName: 'product',
        rootEntityId: null,
    });
});

test('groups take actions and count from the aggregation, request rows from themselves', () => {
    const summaries = filters.groupSummaries({
        buckets: [{
            key: 'op',
            roots: { buckets: [{ key: ID, count: 3, actions: { buckets: [{ key: 'created' }, { key: 'updated' }] } }] },
        }],
    });
    const summary = (entry) => filters.summaryOf({ operationId: 'op', rootEntityId: ID, ...entry }, summaries);

    assert.deepEqual(summary({ action: 'updated' }), { count: 3, actions: ['created', 'updated'] });
    assert.deepEqual(summary({ action: 'called', rootEntityId: null }), { count: 1, actions: ['called'] });
});

test('each shape of changes is described', () => {
    const fields = describeChanges('updated', [{ field: 'name' }, { field: 'stock', old: null, new: 0, truncated: true }]);

    assert.equal(fields.rows[0].recorded, false);
    assert.deepEqual(fields.rows[1], { field: 'stock', recorded: true, old: 'null', new: '0', truncated: true });
    assert.equal(describeChanges('called', { id: 'x', status: 204 }).rows.length, 2);
    assert.equal(describeChanges('login', { confirmation: true }).type, 'confirmation');
    assert.equal(describeChanges('login_failed', null).type, 'none');
    assert.equal(describeChanges('deleted', []).type, 'none');
});

test('day boundaries follow the time zone, across clock changes too', () => {
    assert.equal(dayBoundary('2026-03-29T00:00:00+00:00', 'start', 'Europe/Berlin'), '2026-03-28T23:00:00.000Z');
    assert.equal(dayBoundary('2026-03-29', 'end', 'Europe/Berlin'), '2026-03-29T21:59:59.999Z');
    assert.equal(dayBoundary(null, 'start', 'UTC'), null);
    assert.equal(startOfToday('Europe/Berlin', new Date('2026-12-28T23:30:00Z')), '2026-12-28T23:00:00.000Z');
});

test('saved values stay selectable and errors are keyed by their pointer', () => {
    assert.deepEqual(selectOptions(['b'], ['gone']).map((option) => option.value), ['b', 'gone']);
    assert.deepEqual(errorsByKey([{ source: { pointer: '/retentionDays' }, detail: 'No.' }]), { retentionDays: 'No.' });
});

test('the entity filter finds a child entity by its own name, and a root by its root name', () => {
    assert.deepEqual(filters.buildFilters({ entityName: 'product_translation' }, noDates, null, Criteria), [
        Criteria.multi('OR', [
            Criteria.equals('entityName', 'product_translation'),
            Criteria.equals('rootEntityName', 'product_translation'),
        ]),
    ]);

    const link = filters.buildFilters(
        { record: { rootEntityName: 'product', rootEntityId: ID } },
        noDates,
        null,
        Criteria,
    );

    assert.deepEqual(link, [Criteria.equals('rootEntityName', 'product'), Criteria.equals('rootEntityId', ID)]);
});

test('the user filter is aggregated from the entries, not read from the user table', () => {
    class UserCriteria {
        static terms(name, field, limit, sort, aggregation) {
            return { name, field, limit: limit ?? null, sort: sort ?? null, aggregation: aggregation ?? null };
        }

        constructor(page, limit) {
            this.page = page;
            this.limit = limit;
            this.aggregations = [];
        }

        setTotalCountMode(mode) {
            this.totalCountMode = mode;
        }

        addAggregation(aggregation) {
            this.aggregations.push(aggregation);
        }
    }

    const criteria = filters.userOptionsCriteria(UserCriteria);

    assert.equal(criteria.limit, 1);
    assert.equal(criteria.totalCountMode, 0);
    assert.deepEqual(criteria.aggregations, [
        UserCriteria.terms('users', 'userId', null, null, UserCriteria.terms('names', 'userName')),
    ]);
});

test('user options skip entries without a user and keep every name of a renamed one', () => {
    const names = (...keys) => ({ buckets: keys.map((key) => ({ key })) });

    assert.deepEqual(filters.userOptions({
        buckets: [
            { key: 'u2', names: names('zoe') },
            { key: 'u1', names: names('amy', 'amy.b') },
            { key: 'u3', names: names('') },
            { key: '', names: names('') },
        ],
    }), [
        { value: 'u1', label: 'amy, amy.b' },
        { value: 'u3', label: 'u3' },
        { value: 'u2', label: 'zoe' },
    ]);
    assert.deepEqual(filters.userOptions(undefined), []);
});
