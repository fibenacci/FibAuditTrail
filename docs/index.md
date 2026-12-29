# FibAuditTrail docs

| Spec | Status | Coverage |
|---|---|---|
| [Admin audit trail](spec/admin-audit-trail.md) | accepted | — |

## Administration module

| Element | Value |
|---|---|
| Module | `fib-audit-trail`, Settings > System > Audit trail |
| Routes | `fib.audit.trail.index.entries` (query `rootEntityName`, `rootEntityId`), `fib.audit.trail.index.settings` |
| ACL roles | `fib_audit_trail.viewer`, `fib_audit_trail.editor` |
| *History* action | overrides of the product, customer, order and category detail pages |

Unit tests of the module's logic:

```bash
docker run --rm -v "$PWD:/workspace:ro" -w /workspace node:22.22.0-alpine node --test tests/Administration/entries.test.mjs
```

The compiled bundle under `src/Resources/public/administration` is not committed; build the administration
of the surrounding Shopware project after installing the plugin.
