// Pure builders for the criteria of the entries list.
const HEX_ID = /^[0-9a-f]{32}$/;

export const REQUEST_ACTIONS = ['called', 'login', 'login_failed'];

/** The period quick filters, with the days before today each one reaches back. */
export const PERIODS = { today: 0, last7Days: 6, last30Days: 29 };

/** A click on a quick filter: it toggles, and a period switches the other periods off. */
export function quickFilterChange(state, name) {
    const others = name in PERIODS ? Object.keys(PERIODS).filter((period) => period !== name) : [];

    return { ...Object.fromEntries(others.map((period) => [period, false])), [name]: !state[name] };
}

/** How many days the active period reaches back, or null without one. */
export function activePeriodDays(state) {
    const period = Object.keys(PERIODS).find((name) => state[name]);

    return period ? PERIODS[period] : null;
}

/** The newest changes and calls, one row per operation and root entity, without logins and any count. */
export function latestCriteria(Criteria, limit) {
    const criteria = new Criteria(1, limit);

    criteria.addFilter(Criteria.not('AND', [Criteria.equalsAny('action', ['login', 'login_failed'])]));
    criteria.addGrouping('operationId');
    criteria.addGrouping('rootEntityName');
    criteria.addGrouping('rootEntityId');
    criteria.addSorting(Criteria.sort('createdAt', 'DESC'));
    criteria.setTotalCountMode(0);

    return criteria;
}

export function isUuid(value) {
    return typeof value === 'string' && HEX_ID.test(value);
}

/** The record filter of a deep link, or null without a root entity. An invalid ID is left out. */
export function recordFromQuery(query) {
    const { rootEntityName, rootEntityId } = query ?? {};

    if (!rootEntityName) {
        return null;
    }

    return { rootEntityName, rootEntityId: isUuid(rootEntityId) ? rootEntityId : null };
}

/**
 * Every filter narrows the others. `dates` holds the already converted boundaries.
 *
 * @param {object} state record, entityName, action, userId, entityId, mine, deletions
 * @param {object} dates from, to, since
 * @param {string|null} currentUserId
 * @param {object} Criteria
 */
export function buildFilters(state, dates, currentUserId, Criteria) {
    const filters = [];
    const equals = (field, value) => {
        if (value) {
            filters.push(Criteria.equals(field, value));
        }
    };

    equals('rootEntityName', state.record?.rootEntityName);
    equals('rootEntityId', state.record?.rootEntityId);
    equals('action', state.action);
    equals('userId', state.userId);
    equals('userId', state.mine ? currentUserId : null);
    equals('action', state.deletions ? 'deleted' : null);

    const range = {};

    if (dates.from) {
        range.gte = dates.from;
    }

    if (dates.to) {
        range.lte = dates.to;
    }

    if (Object.keys(range).length > 0) {
        filters.push(Criteria.range('createdAt', range));
    }

    if (dates.since) {
        filters.push(Criteria.range('createdAt', { gte: dates.since }));
    }

    // A child entity (translation, price) is never a root, so both names have to match.
    if (state.entityName) {
        filters.push(Criteria.multi('OR', [
            Criteria.equals('entityName', state.entityName),
            Criteria.equals('rootEntityName', state.entityName),
        ]));
    }

    const entityId = (state.entityId ?? '').trim();

    if (entityId) {
        const queries = [Criteria.equals('entityId', entityId)];

        if (isUuid(entityId.toLowerCase())) {
            queries.push(Criteria.equals('rootEntityId', entityId.toLowerCase()));
        }

        filters.push(Criteria.multi('OR', queries));
    }

    return filters;
}

/** The users are read from the entries, so a viewer needs no access to the user table. */
export function userOptionsCriteria(Criteria) {
    const criteria = new Criteria(1, 1);

    criteria.setTotalCountMode(0);
    criteria.addAggregation(Criteria.terms('users', 'userId', null, null, Criteria.terms('names', 'userName')));

    return criteria;
}

/** One option per user ID; a renamed user is listed with every recorded name. */
export function userOptions(aggregation) {
    return (aggregation?.buckets ?? [])
        .filter((user) => user.key)
        .map((user) => {
            const names = (user.names?.buckets ?? []).map((name) => name.key).filter(Boolean);

            return { value: user.key, label: names.join(', ') || user.key };
        })
        .sort((a, b) => a.label.localeCompare(b.label));
}

export function rowKey(entry) {
    return REQUEST_ACTIONS.includes(entry.action)
        ? entry.id
        : [entry.operationId, entry.rootEntityName, entry.rootEntityId].join('-');
}

/** Turns the nested terms aggregation into `rowKey without entity name` => { actions, count }. */
export function groupSummaries(aggregation) {
    const summaries = {};

    (aggregation?.buckets ?? []).forEach((operation) => {
        (operation.roots?.buckets ?? []).forEach((root) => {
            summaries[`${operation.key}-${root.key}`] = {
                count: Number(root.count),
                actions: (root.actions?.buckets ?? []).map((bucket) => bucket.key),
            };
        });
    });

    return summaries;
}

/** A request row is its own summary; so is a row the aggregation has no bucket for. */
export function summaryOf(entry, summaries) {
    const summary = REQUEST_ACTIONS.includes(entry.action)
        ? null
        : summaries[`${entry.operationId}-${entry.rootEntityId}`];

    return summary ?? { count: REQUEST_ACTIONS.includes(entry.action) ? 1 : null, actions: [entry.action] };
}

/** The label of the filtered record, taken from its newest entry that has one. */
export function recordLabel(record, entries) {
    if (!record?.rootEntityId) {
        return null;
    }

    const match = entries.find((entry) => entry.label
        && entry.rootEntityName === record.rootEntityName
        && entry.rootEntityId === record.rootEntityId);

    return match?.label ?? null;
}

/** The id stands in only once the first load has found no label. */
export function recordCaption(record) {
    const fallback = record.pending ? null : record.rootEntityId;

    return [record.rootEntityName, record.label ?? fallback].filter(Boolean).join(' ');
}
