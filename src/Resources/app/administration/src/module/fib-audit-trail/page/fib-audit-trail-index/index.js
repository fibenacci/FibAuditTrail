import template from './fib-audit-trail-index.html.twig';

Shopware.Component.register('fib-audit-trail-index', {
    template,

    inject: ['acl'],

    metaInfo() {
        return { title: this.$createTitle() };
    },
});
