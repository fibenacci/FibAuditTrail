# FibAuditTrail

Audit trail for the Shopware 6 administration: who changed what, when, and from what
to what.

- Records creates, updates and deletes made through the Admin API, per entity.
- You pick the recorded entities in the administration. A picked entity brings its
  translations, child entities and assignments.
- Masking by name: entities and fields can be recorded by field name only, and fields
  named like credentials are never stored with a value. A field whose name says nothing
  about its content is recorded like any other, so check the lists for your plugins.
- Integrations are off by default and can be added one by one.
- Selected action routes (plugin lifecycle, cache clear, indexing) and logins can be
  recorded too.
- Entries expire after a retention period (default 90 days), except those about the plugin's own
  settings, which are kept.
- A delete also records the translations, child entities and subcategories or variants
  the database removes with the record, but not assignments or search keywords.
- Entries carry a readable label (product number, order number, …), are grouped per
  save and searchable.
- *History* action on product, customer, order and category detail pages.
- A card on the dashboard with the five latest changes, reloaded every minute; it can be switched off.

Pre-release (0.1.0). The contract is
[docs/spec/admin-audit-trail.md](docs/spec/admin-audit-trail.md).

## Requirements

- PHP 8.2 or newer
- Shopware 6.6.10 or 6.7
- For retention: the scheduled-task runner and a message consumer running

## Installation

Clone into `custom/plugins/` of a Shopware project, then inside the project's PHP
container:

```bash
bin/console plugin:refresh
bin/console plugin:install --activate FibAuditTrail
bin/build-administration.sh
bin/console cache:clear
```

The administration bundle is not part of the repository; the build step creates it.

## Settings

Settings → Audit trail → Settings.

| Setting | Meaning |
|---|---|
| Recorded entities | what is recorded; everything else is not |
| Recorded without values | entities whose entries say which field changed, not the values |
| Fields without values | field names masked in every entity |
| Integrations | integrations whose writes are recorded; none by default |
| Recorded routes | Admin API action routes to record |
| Logins | record successful and failed administration logins |
| Retention | days until an entry is deleted; `0` keeps entries |
| Dashboard | show the card with the latest changes on the dashboard |

## Permissions

The viewer role lists entries; an entry of an entity write additionally needs the read
privilege for that entity. The editor role changes the settings. A user or integration
with Shopware's own write privileges on system configuration can also change them
through the core API, bypassing the editor role and its validation; the change is still
recorded.

## Development

Everything runs in Docker; nothing is needed on the host besides Docker and `make`.

```bash
make build             # PHP image
make install           # Shopware project and dev tools, in a Docker volume
make test              # unit tests
make test-integration  # integration tests against MariaDB, in a fresh database
make test-admin        # administration tests
make lint              # code style, PHPStan and PHPMD
make lint-admin        # ESLint on the administration sources and their tests
make validate          # composer.json, workflows, Dockerfile, install script, compose file
make cs-fix            # fix the code style
```

The checks run against what `make install` put there, 6.6 by default. Switching versions replaces the project:

```bash
make install SHOPWARE_VERSION='~6.7.0'
make lint test test-integration
```

`docker compose down -v` removes the volumes.

A complete shop to look at the administration module, 6.6 on port 8892 and 6.7 on port 8893:

```bash
make shop-up        # http://localhost:8892/admin, user admin, password shopware (Dockware defaults)
make shop-install   # install and activate the plugin, build the administration
make shop-admin     # rebuild the plugin's administration after a change
make test-e2e       # browser tests against that shop
make shop-down      # stop it and drop its data
```

For 6.7, add `SHOP_SERVICE=shopware67` to each shop target. Both shops build into the same
`src/Resources/public/administration/`, so rebuild after switching. The instances are throwaways with their own
database inside the container.

## What it is not

A compliance record. Raw SQL, system-context writes and database cascades other than the
ones of a delete named above leave no entry.

## License

MIT
