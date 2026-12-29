import template from './fib-audit-trail-settings.html.twig';
import './fib-audit-trail-settings.scss';
import { rethrowUnexpected } from '../../util/errors';
import { SETTING_KEYS, errorsByKey, parseRetentionDays, selectOptions } from '../../util/settings';

const { Component, Mixin } = Shopware;

Component.register('fib-audit-trail-settings', {
    template,

    inject: ['repositoryFactory', 'fibAuditTrailApiService', 'acl'],

    mixins: [
        Mixin.getByName('notification'),
    ],

    data() {
        return {
            settings: null,
            options: { entities: [], routes: [] },
            errors: {},
            isLoading: false,
            isSaveSuccessful: false,
        };
    },

    computed: {
        integrationRepository() {
            return this.repositoryFactory.create('integration');
        },

        recordedEntityOptions() {
            return selectOptions(this.options.entities, this.settings.recordedEntities);
        },

        namesOnlyEntityOptions() {
            return selectOptions(this.options.entities, this.settings.namesOnlyEntities);
        },

        routeOptions() {
            return selectOptions(this.options.routes, this.settings.recordedRoutes);
        },
    },

    created() {
        this.load();
    },

    methods: {
        async load() {
            this.isLoading = true;

            try {
                const [settings, options] = await Promise.all([
                    this.fibAuditTrailApiService.getSettings(),
                    this.fibAuditTrailApiService.getOptions(),
                ]);
                this.options = options;
                this.settings = settings;
            } catch (error) {
                // Without the saved values the form stays hidden, so it cannot overwrite them.
                this.createNotificationError({ message: this.$tc('fib-audit-trail.settings.loadError') });
                rethrowUnexpected(error);
            } finally {
                this.isLoading = false;
            }
        },

        onRetentionInput(value) {
            this.settings.retentionDays = value;
            this.validateRetention();
        },

        validateRetention() {
            const days = parseRetentionDays(this.settings.retentionDays);

            if (days === null) {
                this.errors.retentionDays = this.$tc('fib-audit-trail.settings.retentionDaysInvalid');
            } else {
                delete this.errors.retentionDays;
            }

            return days;
        },

        async onSave() {
            this.isSaveSuccessful = false;
            this.errors = {};

            const retentionDays = this.validateRetention();

            if (retentionDays === null) {
                this.createNotificationError({ message: this.$tc('fib-audit-trail.settings.saveError') });
                return;
            }

            this.isLoading = true;

            const values = {
                ...Object.fromEntries(SETTING_KEYS.map((key) => [key, this.settings[key]])),
                retentionDays,
            };

            try {
                this.settings = await this.fibAuditTrailApiService.saveSettings(values);
                this.isSaveSuccessful = true;
                this.createNotificationSuccess({ message: this.$tc('fib-audit-trail.settings.saved') });
            } catch (error) {
                if (error?.response?.status === 400) {
                    this.errors = errorsByKey(error.response.data?.errors);
                }

                this.createNotificationError({ message: this.$tc('fib-audit-trail.settings.saveError') });
                rethrowUnexpected(error);
            } finally {
                this.isLoading = false;
            }
        },
    },
});
