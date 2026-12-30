import template from './fib-audit-trail-dashboard-card.html.twig';
import './fib-audit-trail-dashboard-card.scss';
import { rethrowUnexpected } from '../../util/errors';
import { latestCriteria, rowKey } from '../../util/entry-filters';
import { rowDisplay, userText } from '../../util/entry-format';
import { startPolling } from '../../util/polling';

const { Criteria } = Shopware.Data;

const ROWS = 5;
const RELOAD_AFTER = 60_000;

Shopware.Component.register('fib-audit-trail-dashboard-card', {
    template,

    inject: ['repositoryFactory', 'fibAuditTrailApiService', 'acl'],

    data() {
        return {
            // Null until the first load has succeeded: a dashboard shows no card rather than an error.
            entries: null,
            stopPolling: null,
        };
    },

    computed: {
        entryRepository() {
            return this.repositoryFactory.create('fib_audit_trail_entry');
        },

        dateFilter() {
            return Shopware.Filter.getByName('date');
        },
    },

    created() {
        this.start();
    },

    beforeUnmount() {
        this.stopPolling?.();
    },

    methods: {
        async start() {
            if (!this.acl.can('fib_audit_trail.viewer')) {
                return;
            }

            try {
                const { showDashboardCard } = await this.fibAuditTrailApiService.getSettings();

                if (!showDashboardCard) {
                    return;
                }
            } catch (error) {
                rethrowUnexpected(error);
                return;
            }

            await this.load();
            this.stopPolling = startPolling(() => this.load(), RELOAD_AFTER);
        },

        async load() {
            try {
                this.entries = [...await this.entryRepository.search(latestCriteria(Criteria, ROWS))];
            } catch (error) {
                // The rows shown stay; the next round tries again.
                rethrowUnexpected(error);
            }
        },

        rowKey,
        rowDisplay,

        historyRoute(entry) {
            return {
                name: 'fib.audit.trail.index.entries',
                query: { rootEntityName: entry.rootEntityName, rootEntityId: entry.rootEntityId },
            };
        },

        actionLabel(action) {
            return this.$tc(`fib-audit-trail.actions.${action}`);
        },

        userLabel(entry) {
            return userText(entry, (key) => this.$tc(`fib-audit-trail.entries.${key}`));
        },
    },
});
