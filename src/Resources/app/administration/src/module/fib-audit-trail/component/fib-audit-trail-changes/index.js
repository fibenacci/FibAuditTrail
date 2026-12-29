import template from './fib-audit-trail-changes.html.twig';
import './fib-audit-trail-changes.scss';
import { describeChanges } from '../../util/entry-format';

Shopware.Component.register('fib-audit-trail-changes', {
    template,

    props: {
        entry: {
            type: Object,
            required: true,
        },
    },

    computed: {
        description() {
            return describeChanges(this.entry.action, this.entry.changes, this.entry.entityName);
        },
    },
});
