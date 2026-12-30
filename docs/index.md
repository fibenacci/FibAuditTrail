# FibAuditTrail docs

| Spec | Status | Coverage |
|---|---|---|
| [Admin audit trail](spec/admin-audit-trail.md) | accepted | 34/34 with a test; in part untested: B4 (synchronous handler), B27 (history button on customer and order) |

## Administration module

| Element | Value |
|---|---|
| Module | `fib-audit-trail`, Settings > System > Audit trail |
| Routes | `fib.audit.trail.index.entries` (query `rootEntityName`, `rootEntityId`), `fib.audit.trail.index.settings` |
| ACL roles | `fib_audit_trail.viewer`, `fib_audit_trail.editor` |
| *History* action | overrides of the product, customer, order and category detail pages |
| Dashboard card | `fib-audit-trail-dashboard-card`, placed by an override of `sw-dashboard-index` (block `sw_dashboard_index_content_info_grid`); setting `showDashboardCard` |

Tests of the module's logic, and ESLint on its sources:

```bash
make test-admin
make lint-admin
```

Browser tests of the module in a test shop, with Playwright, on 6.6 and with `SHOP_SERVICE=shopware67` on 6.7:

```bash
make shop-up shop-install
make test-e2e
```

Each test creates the records it looks at through the Admin API; the trace of a failed test lands in `var/e2e`.

The compiled bundle under `src/Resources/public/administration` is not committed; build the administration
of the surrounding Shopware project after installing the plugin. In the local test shop, `make shop-admin`
does that for the plugin. CI builds it in both shops, fails when no bundle comes out, and runs the browser tests against the result.
