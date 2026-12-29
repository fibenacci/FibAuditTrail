Shopware.Service('privileges').addPrivilegeMappingEntry({
    category: 'permissions',
    parent: null,
    key: 'fib_audit_trail',
    roles: {
        viewer: {
            privileges: [
                'fib_audit_trail.viewer',
                'fib_audit_trail_entry:read',
            ],
            dependencies: [],
        },
        editor: {
            privileges: [
                'fib_audit_trail.editor',
                'integration:read',
            ],
            dependencies: ['fib_audit_trail.viewer'],
        },
    },
});
