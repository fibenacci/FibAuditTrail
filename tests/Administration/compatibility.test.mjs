import assert from 'node:assert/strict';
import { readdirSync, readFileSync } from 'node:fs';
import { test } from 'node:test';

const root = '../../src/Resources/app/administration/src';
const { currentUser } = await import(`${root}/module/fib-audit-trail/util/session.js`);
const { rethrowUnexpected } = await import(`${root}/module/fib-audit-trail/util/errors.js`);

const user = { id: 'me' };

test('the session is read from the Vuex state on 6.6, without touching the store', () => {
    const shopware = {
        State: { get: (name) => (name === 'session' ? { currentUser: user } : undefined) },
        Store: { get: () => assert.fail('6.6 has no session store') },
    };

    assert.equal(currentUser(shopware), user);
});

test('the session is read from the Pinia store on 6.7 and later', () => {
    const Store = { get: (name) => (name === 'session' ? { currentUser: user } : undefined) };

    assert.equal(currentUser({ State: { get: () => undefined }, Store }), user);
    assert.equal(currentUser({ Store }), user);
});

test('only an error without a response is rethrown', () => {
    const defect = new TypeError('broken');

    assert.throws(() => rethrowUnexpected(defect), (error) => error === defect);
    assert.doesNotThrow(() => rethrowUnexpected({ response: { status: 500 } }));
});

// 6.7 reads a third argument after a number as options, so the placeholders stay empty.
test('no template passes translation parameters behind a plural choice', () => {
    const directory = new URL(`${root}/`, import.meta.url);
    const files = readdirSync(directory, { recursive: true }).filter((file) => /\.(twig|js)$/.test(file));

    assert.ok(files.length > 0);

    for (const file of files) {
        assert.doesNotMatch(readFileSync(new URL(file, directory), 'utf8'), /\$tc?\([^()]*,\s*\d+\s*,/, file);
    }
});
