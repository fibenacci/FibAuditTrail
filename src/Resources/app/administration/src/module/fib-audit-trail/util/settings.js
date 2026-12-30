export const SETTING_KEYS = [
    'recordedEntities',
    'namesOnlyEntities',
    'namesOnlyFields',
    'integrationIds',
    'recordedRoutes',
    'recordLogins',
    'retentionDays',
    'showDashboardCard',
];

/** A saved value stays listed after its entity or route is gone. */
export function selectOptions(available, selected) {
    return [...new Set([...available, ...selected])]
        .sort()
        .map((value) => ({ value, label: value }));
}

/** Messages by setting name, read from the `source.pointer` of each API error. */
export function errorsByKey(errors) {
    return (errors ?? []).reduce((result, error) => {
        const key = (error.source?.pointer ?? '').split('/')[1] ?? '';

        return { ...result, [key]: [result[key], error.detail].filter(Boolean).join(' ') };
    }, {});
}

/** The retention in days as typed, or null unless it is a whole number from 0 up. */
export function parseRetentionDays(input) {
    const text = String(input ?? '').trim();
    const days = Number(text);

    return /^\d+$/.test(text) && Number.isSafeInteger(days) ? days : null;
}
