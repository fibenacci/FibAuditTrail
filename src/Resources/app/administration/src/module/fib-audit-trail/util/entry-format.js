// The three shapes of an entry's `changes`.
const has = (object, key) => Object.prototype.hasOwnProperty.call(object, key);

export function formatValue(value) {
    if (value === undefined) {
        return '—';
    }

    if (value === null) {
        return 'null';
    }

    if (value === '') {
        return '""';
    }

    return typeof value === 'object' ? JSON.stringify(value) : String(value);
}

/** A list that was cut off keeps its complete items, followed by an ellipsis. */
function parseList(value, truncated) {
    const complete = truncated ? `${value.slice(0, value.lastIndexOf(','))}]` : value;

    try {
        const list = JSON.parse(complete);

        if (Array.isArray(list) && list.every((item) => item === null || typeof item !== 'object')) {
            return truncated ? [...list, '…'] : list;
        }
    } catch {
        return null;
    }

    return null;
}

/** A setting's value: lists comma-separated, everything else as `formatValue` shows it. */
export function formatSettingValue(value, truncated = false) {
    const list = typeof value === 'string' && value.startsWith('[') ? parseList(value, truncated) : null;

    return list?.length ? list.join(', ') : formatValue(value);
}

export function describeChanges(action, changes, entityName = null) {
    if (action === 'login' || action === 'login_failed') {
        return { type: changes?.confirmation ? 'confirmation' : 'none', rows: [] };
    }

    if (action === 'called') {
        const { truncated, ...parameters } = changes ?? {};
        const rows = Object.entries(parameters).map(([name, value]) => ({ name, value: formatValue(value) }));

        return { type: rows.length ? 'parameters' : 'none', rows, truncated: truncated === true };
    }

    const rows = (Array.isArray(changes) ? changes : []).map((change) => {
        const truncated = change.truncated === true;
        const format = entityName === 'system_config' && change.field === 'configuration_value'
            ? (value) => formatSettingValue(value, truncated)
            : formatValue;

        return {
            field: change.field,
            recorded: has(change, 'old') || has(change, 'new'),
            old: format(change.old),
            new: format(change.new),
            truncated,
        };
    });

    return { type: rows.length ? 'fields' : 'none', rows };
}

const LOGIN_ACTIONS = ['login', 'login_failed'];

/** A setting without a label is named by its key, which only a create or delete lists. */
function settingKey(entry) {
    if (entry.rootEntityName !== 'system_config' || !Array.isArray(entry.changes)) {
        return null;
    }

    const change = entry.changes.find(({ field }) => field === 'configuration_key');

    return change?.new ?? change?.old ?? null;
}

/** Who an entry is by; `translate` turns a key below `fib-audit-trail.entries` into its text. */
export function userText(entry, translate) {
    if (entry.integrationId) {
        return translate('integration');
    }

    return entry.userName || translate('noUser');
}

/** Tells the rows' toggles apart for a screen reader. */
export function toggleName(entry, prefix, time, position) {
    const { entity, label } = rowDisplay(entry);

    return `${prefix} ${position}: ${[entity, label, time].filter(Boolean).join(', ')}`;
}

/** What a list row shows in its entity and record columns; empty values are null. */
export function rowDisplay(entry) {
    if (LOGIN_ACTIONS.includes(entry.action)) {
        return { entity: null, label: null, confirmation: entry.changes?.confirmation === true };
    }

    return {
        entity: entry.rootEntityName || entry.routeName || null,
        label: entry.label || settingKey(entry) || entry.rootEntityId || null,
        confirmation: false,
    };
}

/** The record an expanded entry names next to its entity; a setting is known by its key, not its id. */
export function detailRecord(entry) {
    if (entry.entityName === 'system_config') {
        return entry.label || settingKey(entry) || entry.entityId || null;
    }

    return entry.entityId || null;
}

/** The name in the heading of an expanded entry; a login has none. */
export function detailName(entry) {
    return LOGIN_ACTIONS.includes(entry.action) ? null : entry.entityName || entry.routeName || null;
}
