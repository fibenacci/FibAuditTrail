import template from './fib-audit-trail-history-button.html.twig';
import './fib-audit-trail-history-button.scss';

Shopware.Component.register('fib-audit-trail-history-button', {
    template,

    inject: ['acl'],

    props: {
        entityName: {
            type: String,
            required: true,
        },

        entityId: {
            type: String,
            required: false,
            default: null,
        },
    },

    methods: {
        openHistory() {
            this.$router.push({
                name: 'fib.audit.trail.index.entries',
                query: { rootEntityName: this.entityName, rootEntityId: this.entityId },
            });
        },
    },
});
