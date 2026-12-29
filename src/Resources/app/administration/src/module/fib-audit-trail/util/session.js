/** 6.7 moved the session from the Vuex state (`State.get` returns undefined there) to a Pinia store. */
export function currentUser(shopware) {
    const session = shopware.State?.get?.('session') ?? shopware.Store.get('session');

    return session.currentUser;
}
