import template from './fib-audit-trail-entries.html.twig';
import './fib-audit-trail-entries.scss';
import { dayBoundary, startOfDaysAgo } from '../../util/date';
import { rethrowUnexpected } from '../../util/errors';
import {
    PERIODS,
    REQUEST_ACTIONS,
    activePeriodDays,
    buildFilters,
    groupSummaries,
    quickFilterChange,
    recordCaption,
    recordFromQuery,
    recordLabel,
    rowKey,
    summaryOf,
    userOptions,
    userOptionsCriteria,
} from '../../util/entry-filters';
import { detailName, detailRecord, rowDisplay, toggleName, userText } from '../../util/entry-format';
import { PAGE_SIZES, fallbackPage, hasNextPage } from '../../util/pagination';
import { currentUser } from '../../util/session';

const { Component, Mixin } = Shopware;
const { Criteria } = Shopware.Data;

const DETAIL_LIMIT = 500;
const ACTIONS = ['created', 'updated', 'deleted', 'called', 'login', 'login_failed'];

function pendingRecord(query) {
    const record = recordFromQuery(query);

    return record ? { ...record, pending: true } : null;
}

Component.register('fib-audit-trail-entries', {
    template,

    inject: ['repositoryFactory', 'acl'],

    mixins: [
        Mixin.getByName('listing'),
        Mixin.getByName('notification'),
    ],

    data() {
        return {
            // Filters live here, not in the URL; only the deep link is read from it.
            disableRouteParams: true,
            entries: [],
            summaries: {},
            details: {},
            isLoading: false,
            requestNumber: 0,
            total: 0,
            limit: 25,
            term: '',
            record: pendingRecord(this.$route.query),
            entityName: null,
            action: null,
            userId: null,
            users: [],
            usersLoaded: false,
            usersLoading: false,
            dateFrom: null,
            dateTo: null,
            entityId: '',
            mine: false,
            today: false,
            last7Days: false,
            last30Days: false,
            deletions: false,
        };
    },

    computed: {
        entryRepository() {
            return this.repositoryFactory.create('fib_audit_trail_entry');
        },

        currentUser() {
            return currentUser(Shopware);
        },

        entityOptions() {
            return [...Shopware.EntityDefinition.getDefinitionRegistry().keys()]
                .sort()
                .map((value) => ({ value, label: value }));
        },

        actionOptions() {
            return ACTIONS.map((value) => ({ value, label: this.actionLabel(value) }));
        },

        recordText() {
            return this.record ? recordCaption(this.record) : '';
        },

        pageSizes() {
            return PAGE_SIZES;
        },

        hasNext() {
            return hasNextPage(this.total, this.limit);
        },

        quickFilters() {
            return ['mine', ...Object.keys(PERIODS), 'deletions'];
        },

        dateFilter() {
            return Shopware.Filter.getByName('date');
        },
    },

    watch: {
        '$route.query'(query) {
            if (this.$route.name !== 'fib.audit.trail.index.entries') {
                return;
            }

            this.record = pendingRecord(query);
            this.reload();
        },
    },

    mounted() {
        // The fields render late and replace their inputs, so the names are set on every change.
        this.inputObserver = new MutationObserver(() => this.nameInputs());
        this.inputObserver.observe(this.$el, { childList: true, subtree: true });
        this.nameInputs();
    },

    beforeUnmount() {
        this.inputObserver?.disconnect();
    },

    methods: {
        // The search field and, on 6.7, the date pickers render an input without a name of its own.
        nameInputs() {
            const names = {
                search: this.$tc('fib-audit-trail.filter.search'),
                'filter-from': this.$tc('fib-audit-trail.filter.from'),
                'filter-to': this.$tc('fib-audit-trail.filter.to'),
            };

            Object.entries(names).forEach(([hook, name]) => {
                this.$el.querySelectorAll(`.fib-audit-trail-entries__${hook} input`).forEach((input) => {
                    if (input.getAttribute('aria-label') !== name) {
                        input.setAttribute('aria-label', name);
                    }
                });
            });
        },

        // The aggregation reads the whole table, so it waits until the filter is opened.
        async onUserFilterToggle(isOpen) {
            if (!isOpen || this.usersLoaded || this.usersLoading) {
                return;
            }

            this.usersLoading = true;

            try {
                const result = await this.entryRepository.search(userOptionsCriteria(Criteria));

                this.users = userOptions(result.aggregations.users);
                this.usersLoaded = true;
                await this.$nextTick();

                // The select copies its options when it opens, so an open list has to be filled again.
                if (this.$refs.userFilter?.isExpanded) {
                    this.$refs.userFilter.search();
                }
            } catch (error) {
                this.createNotificationError({ message: this.$tc('fib-audit-trail.entries.loadError') });
                rethrowUnexpected(error);
            } finally {
                this.usersLoading = false;
            }
        },

        baseCriteria(page, limit) {
            const criteria = new Criteria(page, limit);
            const timeZone = this.currentUser?.timeZone ?? 'UTC';
            const days = activePeriodDays(this);
            const dates = {
                from: dayBoundary(this.dateFrom, 'start', timeZone),
                to: dayBoundary(this.dateTo, 'end', timeZone),
                since: days === null ? null : startOfDaysAgo(days, timeZone),
            };

            buildFilters(this, dates, this.currentUser?.id, Criteria)
                .forEach((filter) => criteria.addFilter(filter));

            if (this.term) {
                criteria.setTerm(this.term);
            }

            return criteria;
        },

        groupCriteria() {
            const criteria = this.baseCriteria(this.page, this.limit);

            criteria.addGrouping('operationId');
            criteria.addGrouping('rootEntityName');
            criteria.addGrouping('rootEntityId');
            criteria.addSorting(Criteria.sort('createdAt', 'DESC'));
            // Next pages only: an exact total of the groups costs as much as the page itself.
            criteria.setTotalCountMode(2);

            return criteria;
        },

        async loadSummaries(entries) {
            const operationIds = [...new Set(entries
                .filter((entry) => !REQUEST_ACTIONS.includes(entry.action))
                .map((entry) => entry.operationId))];

            if (operationIds.length === 0) {
                return {};
            }

            const criteria = this.baseCriteria(1, 1);

            criteria.setTotalCountMode(0);
            criteria.addFilter(Criteria.equalsAny('operationId', operationIds));
            criteria.addAggregation(Criteria.terms(
                'operations',
                'operationId',
                null,
                null,
                Criteria.terms('roots', 'rootEntityId', null, null, Criteria.terms('actions', 'action')),
            ));

            const result = await this.entryRepository.search(criteria);

            return groupSummaries(result.aggregations.operations);
        },

        async getList() {
            this.requestNumber += 1;
            const requestNumber = this.requestNumber;
            this.isLoading = true;

            try {
                const result = await this.entryRepository.search(this.groupCriteria());
                const previousPage = fallbackPage(this.page, result.length);

                if (previousPage !== null && requestNumber === this.requestNumber) {
                    this.page = previousPage;
                    this.getList();
                    return;
                }

                const summaries = await this.loadSummaries([...result]);

                // A later request has replaced this one.
                if (requestNumber !== this.requestNumber) {
                    return;
                }

                this.entries = [...result];
                this.summaries = summaries;
                this.details = {};
                this.total = result.total;

                // Kept on the record, so other filters that empty the list do not lose it.
                if (this.record) {
                    this.record.label ??= recordLabel(this.record, this.entries);
                    this.record.pending = false;
                }
            } catch (error) {
                if (requestNumber === this.requestNumber) {
                    this.entries = [];
                    this.total = 0;
                    this.createNotificationError({ message: this.$tc('fib-audit-trail.entries.loadError') });
                }

                rethrowUnexpected(error);
            } finally {
                if (requestNumber === this.requestNumber) {
                    this.isLoading = false;
                }
            }
        },

        reload() {
            this.page = 1;
            this.getList();
        },

        setFilter(name, value) {
            // A select closed without a choice emits its unchanged value.
            if ((value ?? null) === this[name]) {
                return;
            }

            this[name] = value ?? null;
            this.reload();
        },

        goToPage(page) {
            this.onPageChange({ page, limit: this.limit });
        },

        setPageSize(limit) {
            this.onPageChange({ page: 1, limit: Number(limit) });
        },

        onSearchTerm(value) {
            this.term = value ?? '';
            this.reload();
        },

        toggleQuickFilter(name) {
            Object.assign(this, quickFilterChange(this, name));
            this.reload();
        },

        removeRecordFilter() {
            this.record = null;

            if (Object.keys(this.$route.query).length > 0) {
                // The query watcher reloads.
                this.$router.replace({ name: this.$route.name, query: {} });
                return;
            }

            this.reload();
        },

        rowKey,
        rowDisplay,
        toggleName,
        detailName,
        detailRecord,

        summary(entry) {
            return summaryOf(entry, this.summaries);
        },

        actionLabel(action) {
            return this.$tc(`fib-audit-trail.actions.${action}`);
        },

        userLabel(entry) {
            return userText(entry, (key) => this.$tc(`fib-audit-trail.entries.${key}`));
        },

        async toggleRow(entry) {
            const key = rowKey(entry);

            if (this.details[key]) {
                delete this.details[key];
                return;
            }

            if (REQUEST_ACTIONS.includes(entry.action)) {
                this.details[key] = { isLoading: false, entries: [entry], total: 1 };
                return;
            }

            this.details[key] = { isLoading: true, entries: [], total: 0 };

            const criteria = new Criteria(1, DETAIL_LIMIT);
            criteria.addFilter(Criteria.equals('operationId', entry.operationId));
            criteria.addFilter(Criteria.equals('rootEntityName', entry.rootEntityName));
            criteria.addFilter(Criteria.equals('rootEntityId', entry.rootEntityId));
            criteria.addSorting(Criteria.sort('createdAt', 'ASC'));
            criteria.addSorting(Criteria.sort('entityName', 'ASC'));
            criteria.setTotalCountMode(1);

            try {
                const result = await this.entryRepository.search(criteria);

                // Closed or replaced by a new list in the meantime.
                if (this.details[key]) {
                    this.details[key] = { isLoading: false, entries: [...result], total: result.total };
                }
            } catch (error) {
                delete this.details[key];
                this.createNotificationError({ message: this.$tc('fib-audit-trail.entries.loadError') });
                rethrowUnexpected(error);
            }
        },
    },
});
