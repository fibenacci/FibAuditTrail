import { randomUUID } from 'node:crypto';
import { env } from 'node:process';

// The defaults are those of the Dockware test shops in docker-compose.yml.
export const shopUrl = env.SHOP_URL ?? 'http://localhost:8892';
export const user = env.SHOP_USER ?? 'admin';
export const password = env.SHOP_PASSWORD ?? 'shopware';

const DEFAULT_CURRENCY = 'b7d2554b0ce847cd82f3ac9bd1c0dfca';

/** A product's number is its label in the trail; one word, so the search matches nothing else. */
export function productNumber(id) {
    return `e2e${id.slice(0, 12)}`;
}

export function entriesPath(query = {}) {
    const search = new URLSearchParams(query).toString();

    return `/admin#/fib/audit/trail/index/entries${search ? `?${search}` : ''}`;
}

/** Admin API as the administration user, so the trail records what it writes. */
export async function adminApi() {
    const login = await fetch(`${shopUrl}/api/oauth/token`, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ grant_type: 'password', client_id: 'administration', scopes: 'write', username: user, password }),
    });

    if (!login.ok) {
        throw new Error(`Login to ${shopUrl} failed with ${login.status}`);
    }

    const { access_token: token } = await login.json();

    const headers = { Authorization: `Bearer ${token}`, 'Content-Type': 'application/json', Accept: 'application/json' };

    async function call(method, path, body) {
        const response = await fetch(`${shopUrl}/api${path}`, {
            method,
            headers,
            body: body === undefined ? undefined : JSON.stringify(body),
        });

        if (!response.ok) {
            throw new Error(`${method} ${path} failed with ${response.status}: ${await response.text()}`);
        }

        return response.status === 204 ? null : response.json();
    }

    return {
        call,

        /** A fresh 6.7 shop asks its user about data sharing in a dialog over every page; 6.6 has no such question. */
        async declineDataSharing() {
            const response = await fetch(`${shopUrl}/api/consents`, { headers });

            if (response.ok && (await response.json()).product_analytics?.status === 'unset') {
                await call('POST', '/consents/revoke', { consent: 'product_analytics' });
            }
        },

        async createProduct(name) {
            const id = randomUUID().replaceAll('-', '');
            const { data } = await call('POST', '/search/tax', { limit: 1 });

            await call('POST', '/product', {
                id,
                name,
                productNumber: productNumber(id),
                stock: 10,
                taxId: data[0].id,
                price: [{ currencyId: DEFAULT_CURRENCY, gross: 11.9, net: 10, linked: false }],
            });

            return id;
        },

        async createCategory(name) {
            const id = randomUUID().replaceAll('-', '');

            await call('POST', '/category', { id, name });

            return id;
        },
    };
}
