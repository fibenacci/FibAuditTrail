import './acl';
import './component/fib-audit-trail-changes';
import './component/fib-audit-trail-dashboard-card';
import './component/fib-audit-trail-history-button';
import './page/fib-audit-trail-index';
import './page/fib-audit-trail-entries';
import './page/fib-audit-trail-settings';

import deDE from './snippet/de-DE.json';
import enGB from './snippet/en-GB.json';

Shopware.Module.register('fib-audit-trail', {
    type: 'plugin',
    name: 'fib-audit-trail',
    title: 'fib-audit-trail.general.title',
    description: 'fib-audit-trail.general.description',
    color: '#9AA8B5',
    icon: 'regular-history',

    snippets: {
        'de-DE': deDE,
        'en-GB': enGB,
    },

    routes: {
        index: {
            component: 'fib-audit-trail-index',
            path: 'index',
            redirect: { name: 'fib.audit.trail.index.entries' },
            meta: {
                privilege: 'fib_audit_trail.viewer',
                parentPath: 'sw.settings.index.system',
            },
            children: {
                entries: {
                    component: 'fib-audit-trail-entries',
                    path: 'entries',
                    meta: {
                        privilege: 'fib_audit_trail.viewer',
                        parentPath: 'sw.settings.index.system',
                    },
                },
                settings: {
                    component: 'fib-audit-trail-settings',
                    path: 'settings',
                    meta: {
                        privilege: 'fib_audit_trail.editor',
                        parentPath: 'sw.settings.index.system',
                    },
                },
            },
        },
    },

    settingsItem: [
        {
            id: 'fib-audit-trail',
            group: 'system',
            to: 'fib.audit.trail.index.entries',
            icon: 'regular-history',
            name: 'fib-audit-trail',
            label: 'fib-audit-trail.general.title',
            privilege: 'fib_audit_trail.viewer',
        },
    ],
});
