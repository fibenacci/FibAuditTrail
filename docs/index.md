# FibAuditTrail docs

| Spec | Status | Coverage |
|---|---|---|
| [Admin audit trail](spec/admin-audit-trail.md) | accepted | 32/32 with a test; in part untested: B4 (synchronous handler), B17 (rendered entries page), B27 (detail page buttons) |

## Administration module

| Element | Value |
|---|---|
| Module | `fib-audit-trail`, Settings > System > Audit trail |
| Routes | `fib.audit.trail.index.entries` (query `rootEntityName`, `rootEntityId`), `fib.audit.trail.index.settings` |
| ACL roles | `fib_audit_trail.viewer`, `fib_audit_trail.editor` |
| *History* action | overrides of the product, customer, order and category detail pages |

Tests of the module's logic, and ESLint on its sources:

```bash
make test-admin
make lint-admin
```

The compiled bundle under `src/Resources/public/administration` is not committed; build the administration
of the surrounding Shopware project after installing the plugin. In the local test shop, `make shop-admin`
does that for the plugin. CI builds it in both shops (`make shop-up`, `make shop-install`) and fails when no
bundle comes out.
