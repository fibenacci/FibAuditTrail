import assert from 'node:assert/strict';
import { test } from 'node:test';

const util = '../../src/Resources/app/administration/src/module/fib-audit-trail/util';
const { pageSizeSteps, recordCaption, recordLabel } = await import(`${util}/entry-filters.js`);
const { describeChanges, detailName, detailRecord, formatSettingValue, rowDisplay, toggleName } = await import(`${util}/entry-format.js`);
const { parseRetentionDays } = await import(`${util}/settings.js`);

const ID = 'a'.repeat(32);

test('retention accepts whole numbers from 0 up and coerces nothing', () => {
    assert.equal(parseRetentionDays('0'), 0);
    assert.equal(parseRetentionDays(0), 0);
    assert.equal(parseRetentionDays(' 90 '), 90);

    for (const input of ['', '  ', null, undefined, '-5', -5, '1.5', '1,5', 1.5, '1e3', 'abc', '9'.repeat(20)]) {
        assert.equal(parseRetentionDays(input), null, String(input));
    }
});

test('the record filter is captioned by its label, and by the ID without one', () => {
    const record = { rootEntityName: 'product', rootEntityId: ID };
    const entry = { rootEntityName: 'product', rootEntityId: ID };
    const label = recordLabel(record, [
        { ...entry, label: null },
        { ...entry, rootEntityId: 'b'.repeat(32), label: 'other' },
        { ...entry, label: 'SW-1' },
        { ...entry, label: 'SW-0' },
    ]);

    assert.equal(label, 'SW-1');
    assert.equal(recordCaption({ ...record, label }), 'product SW-1');
    assert.equal(recordLabel(record, [entry]), null);
    assert.equal(recordCaption({ ...record, label: null }), `product ${ID}`);
    assert.equal(recordLabel({ rootEntityName: 'product', rootEntityId: null }, [{ ...entry, label: 'x' }]), null);
    assert.equal(recordCaption({ rootEntityName: 'product', rootEntityId: null }), 'product');
    assert.equal(recordCaption({ ...record, pending: true }), 'product');
    assert.equal(recordCaption({ ...record, label, pending: true }), 'product SW-1');
});

test('an expanded setting is named by its key, any other entry by its id', () => {
    const setting = { entityName: 'system_config', rootEntityName: 'system_config', entityId: ID };

    assert.equal(detailRecord({ ...setting, label: 'a.b.c' }), 'a.b.c');
    assert.equal(detailRecord({ ...setting, changes: [{ field: 'configuration_key', new: 'x.y' }] }), 'x.y');
    assert.equal(detailRecord({ ...setting, changes: [] }), ID);
    assert.equal(detailRecord({ entityName: 'product', entityId: ID, label: 'SW-1' }), ID);
    assert.equal(detailRecord({ entityName: null, entityId: null }), null);
});

test('the current page size is always a step sw-pagination keeps', () => {
    // The same cut-off as sw-pagination's possibleSteps.
    const shown = (steps, total) => steps.filter((step, index) => index === 0 || steps[index - 1] <= total);

    for (const total of [0, 5, 10, 12, 30, 60, 500]) {
        for (const limit of [10, 25, 50, 75, 100]) {
            assert.ok(shown(pageSizeSteps(limit, total), total).includes(limit), `${limit} of ${total}`);
        }
    }

    assert.deepEqual(pageSizeSteps(25, 500), [10, 25, 50, 75, 100]);
});

test('a login row names no entity or route and marks a password confirmation', () => {
    const login = { routeName: 'api.oauth.token', changes: null };

    for (const action of ['login', 'login_failed']) {
        assert.deepEqual(rowDisplay({ ...login, action }), { entity: null, label: null, confirmation: false });
        assert.equal(rowDisplay({ ...login, action, changes: { confirmation: true } }).confirmation, true);
        assert.equal(detailName({ ...login, action }), null);
    }
});

test('a route row names its route, an entity row its entity and record', () => {
    const called = { action: 'called', routeName: 'api.action.indexing', changes: { status: 204 } };

    assert.deepEqual(rowDisplay(called), { entity: 'api.action.indexing', label: null, confirmation: false });
    assert.equal(detailName(called), 'api.action.indexing');
    assert.equal(rowDisplay({ action: 'updated', rootEntityName: 'product', rootEntityId: ID }).label, ID);
});

test('a setting without a label is named by its configuration key', () => {
    const entry = { action: 'created', rootEntityName: 'system_config', rootEntityId: ID };
    const changes = [{ field: 'configuration_key', new: 'a.b.c' }];

    assert.equal(rowDisplay({ ...entry, changes }).label, 'a.b.c');
    assert.equal(rowDisplay({ ...entry, changes: [{ field: 'configuration_key', old: 'gone' }] }).label, 'gone');
    assert.equal(rowDisplay({ ...entry, changes, label: 'kept' }).label, 'kept');
    assert.equal(rowDisplay({ ...entry, changes: [] }).label, ID);
});

test('setting values are readable', () => {
    assert.equal(formatSettingValue('["product","order"]'), 'product, order');
    assert.equal(formatSettingValue('["product","order","cust', true), 'product, order, …');
    assert.equal(formatSettingValue('[]'), '[]');
    assert.equal(formatSettingValue('[not json'), '[not json');
    assert.equal(formatSettingValue('[{"a":1}]'), '[{"a":1}]');
    assert.equal(formatSettingValue(false), 'false');
    assert.equal(formatSettingValue(14), '14');
    assert.equal(formatSettingValue(undefined), '—');
});

test('only the value of a setting is reformatted', () => {
    const changes = [{ field: 'configuration_value', old: '["a"]', new: '["a","b"]' }];
    const [setting] = describeChanges('updated', changes, 'system_config').rows;

    assert.deepEqual([setting.old, setting.new], ['a', 'a, b']);
    assert.equal(describeChanges('updated', changes, 'product').rows[0].new, '["a","b"]');
});

test('a cut route parameter is marked, not listed as a parameter', () => {
    const cut = describeChanges('called', { status: 204, note: 'abc', truncated: true });

    assert.deepEqual(cut.rows.map(({ name }) => name), ['status', 'note']);
    assert.equal(cut.truncated, true);
    assert.equal(describeChanges('called', { status: 204 }).truncated, false);
});

test('each row toggle is named after its row', () => {
    const product = { action: 'updated', rootEntityName: 'product', rootEntityId: ID, label: 'SW-1' };

    assert.equal(toggleName(product, 'Details', '29.12., 09:18'), 'Details: product, SW-1, 29.12., 09:18');
    assert.equal(toggleName({ action: 'login' }, 'Details', '29.12., 09:11'), 'Details: 29.12., 09:11');
});
