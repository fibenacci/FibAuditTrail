---
status: accepted
plugin: FibAuditTrail
last-reviewed: 2026-12-30
---

# Admin audit trail

## Purpose

Shop operators need to answer "who changed this, when, and from what to what" for
everyday work: a product price that moved, a customer whose group changed, a setting
that was switched. The consumers are the administration users who look that up, and
the shop owner who decides what is recorded.

Writes through the Admin API are recorded per entity, and any entity can be recorded.
What sets this plugin apart from activity logs that record every write with its full
payload is the control over it: which entities, which actors and which field values
are recorded is set in the administration, personal data and credentials are masked,
and the table is bounded by a retention period, from which only the entries about the plugin's own
settings are exempt. It works in any Shopware 6.6.10 or 6.7 shop and depends on no other plugin.

The trail is a working aid and no compliance record. It records what is switched on,
for a limited time, and a missed entry is an error to fix, not a breach.

## Behaviour

### What is recorded

- **B1** A create, update or delete through the Admin API by an administration user
  creates one entry per written entity, when the entity is on the list *recorded
  entities* or is a translation, child entity or assignment of one that is. The entry
  carries the action, the entity name and ID, the user ID, the user name at the time,
  and the time.
- **B2** A write to any other entity creates no entry.
- **B3** A write by an integration creates an entry only when that integration is
  selected in the settings. No integration is selected by default. A request that
  carries both an integration and a user counts as the integration's.
- **B4** A write from the storefront, the Store API, the CLI, a scheduled task, a write
  in a system context, or one by a message handled by a worker creates no entry, also
  when the handler runs with the context of an administration user. A handler that runs
  synchronously within an administration request counts as that request.
- **B5** An entry for a child entity (translation, price, address, line item) also
  carries the name and ID of the root entity it belongs to. An entry for a root entity
  names itself as root.
- **B6** A write the DAL rejects creates no entry.
- **B7** An update that changes no value creates no entry. A create and a delete are
  recorded even when no field is left to list.
- **B8** A request by an administration user to a route on the list *recorded routes*
  creates one entry carrying the route name, the route parameters and the response
  status, whatever that status is. The request body is not recorded. A request
  rejected before authentication has no user and creates no entry.
- **B9** With login recording switched on, a successful administration login creates
  an entry with the user, and a failed one creates an entry without a user and without
  the submitted user name. The administration's password confirmation dialog is
  recorded the same way and marked as a confirmation. An attempt the rate limiter
  rejects creates no entry.

### What an entry contains

- **B10** An update entry lists every changed field with its old and new value.
- **B11** A create entry lists the written fields with their values, a delete entry
  the entity's fields that held a value, with their values before deletion. A delete
  also records what the database removes with the record: its translations, child
  entities and subordinate records of the same entity (subcategories, variants), but
  neither assignments nor product search keywords.
- **B12** For an entity on the list *recorded without values* and its translations,
  child entities and assignments, and for a field on the list *fields without values*
  in any entity, the entry carries the field name only. Inside a recorded JSON value, a
  key on that list has its value replaced by a mask. Field and key names match ignoring
  case, underscores and surrounding spaces (`firstName` is `first_name`); entities are
  matched exactly. One exception: an entry for a sales-channel-specific setting always
  carries `sales_channel_id` with its value (the new one for a create, old and new for
  an update, the old one for a delete).
- **B13** A field that holds a credential is never recorded with a value, whatever the
  settings say: every DAL password field and every field whose name contains
  `password`, `secret`, `token`, `access_key`, `api_key`, `private_key`, `credential`,
  `hash` or `deep_link_code`, compared without case and underscores. The same holds for keys inside a
  recorded JSON value, and for the value of a `system_config` row whose
  `configuration_key` matches.
- **B14** A recorded value longer than 255 characters is cut to 255 and marked as
  truncated. A cut route parameter marks the `called` entry `truncated: true`.
- **B15** `id`, `version_id`, `created_at`, `updated_at`, `created_by_id`,
  `updated_by_id` and foreign keys that repeat the entity's own ID are never listed. A
  row without an ID of its own (translation, assignment) also drops the foreign key that
  repeats the root's ID.

### Failure

- **B16** When recording fails, the write or request it belongs to still succeeds, also
  inside the caller's own transaction, which stays committable. An error with the entity
  name, ID and exception goes to the application log / error tracker.

### Administration

- **B17** The administration lists the entries, newest first, with time, user, action,
  entity, label and entry count, filterable by entity name, entity ID, user, action
  and date range, for users holding the viewer privilege; the changed fields show when
  a row is expanded. The entity filter matches an entry's own entity and its root, and
  an entry of a child entity is found by the ID of its root entity. The list pages with
  *Previous* / *Next* and a page size; it shows no total of its entries or pages, and the
  server looks only a few pages ahead. The options of the user filter load when the filter
  is first opened.
- **B18** The settings page offers, for users holding the editor privilege: the list
  *recorded entities* and the list *recorded without values*, both chosen from the
  entities the shop knows, without translations, assignments and the never-recorded
  ones; the list *fields without values*; the integrations to record; the
  list *recorded routes*, chosen from the Admin API action routes; the login switch;
  the retention period; and whether the dashboard shows the card of B33. A change applies to the next write without a deploy or
  cache clear.
- **B19** The Admin API rejects creating, changing and deleting entries.

### Lifecycle

- **B20** A scheduled task deletes every entry older than the retention period, except
  entries about this plugin's own settings (B29). The default is 90 days; `0` keeps
  entries indefinitely.
- **B21** After installation the lists hold the defaults named under Interface, and
  login recording is on.
- **B22** Uninstalling the plugin without keeping user data drops the table and
  removes the plugin's settings.

### Readability

- **B23** An entry carries the label of its root entity as it was when the entry was
  written: the first of `product_number`, `order_number`, `customer_number`,
  `technical_name`, `name`, `configuration_key`, `username` that the entity has and
  that is not on the list *fields without values* (matched as in B12). `name` is read in
  the system language. An entity with none of them has no label. A delete entry carries the label
  from before the deletion. This plugin's own settings are the exception to the list: their
  label is the configuration key (B29).
- **B24** All entries written by one Admin API request carry the same operation ID.
  The entries list shows one row per operation and root entity, which expands to the
  single entries.
- **B25** The search field of the entries list finds entries by label, entity ID, user
  name and changed field name.
- **B26** The quick filters *My changes*, *Today*, *Last 7 days*, *Last 30 days* and
  *Deletions only* each apply with one click and combine with each other and with the
  other filters; of the three periods one is active at a time. A period includes today
  and starts with its first day in the time zone of the user's profile.
- **B27** The detail pages of product, customer, order and category offer a *History*
  action to users holding the viewer privilege; it opens the entries list filtered to
  that record.

### Access

- **B28** The Admin API returns an entry of an entity write only to a user who holds
  the read privilege for the entry's root entity; administrators see every entry.
  Route and login entries need the viewer privilege only. No Admin API request lets a
  user tell whether a hidden entry matches a criteria.
- **B29** A change to a setting of this plugin creates an entry with the old and the
  new value, whatever the lists say, also by an integration that is not selected and
  when the request that changed it fails afterwards. The entry carries the configuration
  key as its label, also when `configuration_key` is on *fields without values* and when
  the write renames the key, and the cleanup never deletes it.

### Scope edges

- **B30** `user_config`, `notification` and the entries themselves are never recorded,
  also as dependants of a recorded entity.
- **B31** A write to a draft version creates no entry; merging the version records the
  changes it applies to the live record.
- **B32** A setting saved through the administration is recorded as a write to
  `system_config`, although Shopware stores it without the DAL.

### Dashboard

- **B33** The dashboard of the administration shows, to users holding the viewer
  privilege, a card with the five newest operations other than logins: time, user,
  action, entity and label, limited as B28 limits the list. A label opens the entries list filtered to that
  record, a link below opens the whole list. With *Show on the dashboard* switched off
  the card is absent for everyone.
- **B34** While the dashboard is open and its browser tab visible, the card loads its
  rows again every 60 seconds, and at once when the tab becomes visible again. A reload
  that fails keeps the rows shown.

## Interface

| Element | Value |
|---|---|
| Entity | `fib_audit_trail_entry`: `action` (`created` / `updated` / `deleted` / `called` / `login` / `login_failed`), `entity_name`, `entity_id` (string; the joined key parts for an assignment), `root_entity_name`, `root_entity_id`, `label`, `operation_id`, `route_name`, `user_id`, `user_name`, `integration_id`, `changes` (JSON), `fields` (the changed field names, space-separated, for search), `created_at`; indexed on (`operation_id`, `root_entity_name`, `root_entity_id`, `created_at`, `entity_name`), (`root_entity_name`, `root_entity_id`, `created_at`), (`user_id`, `created_at`), `entity_name`, `entity_id`, `label` and `created_at` |
| `changes` | list of `{ field, old?, new?, truncated? }`; for `called` an object of the route parameters, `status` and, if a parameter was cut, `truncated: true`; for `login` and `login_failed` `{"confirmation": true}` on a password confirmation, else `null` |
| Settings | `FibAuditTrail.config.`: `recordedEntities`, `namesOnlyEntities`, `namesOnlyFields`, `integrationIds`, `recordedRoutes`, `recordLogins` (bool), `retentionDays` (int), `showDashboardCard` (bool; without a stored value the card shows) |
| Scheduled task | `fib_audit_trail.cleanup`, daily |
| ACL | `fib_audit_trail.viewer`, `fib_audit_trail.editor` |
| Admin API | `GET`/`POST /api/_action/fib-audit-trail/settings` (read: viewer, write: editor; a write is validated as a whole and rejected with `400` and a pointer per invalid key), `GET /api/_action/fib-audit-trail/options` (editor): the selectable entities and routes; entries are read through the entity API `fib-audit-trail-entry`; the module lists them grouped, with `total-count-mode: 2` |
| Admin module | Settings → Audit trail, tabs *Entries* and *Settings*; the entries route accepts `rootEntityId` as a query filter, which the *History* action and the dashboard card use; the card sits on the dashboard below the two intro cards |

### Defaults after installation

| Setting | Default | Why |
|---|---|---|
| *Recorded entities* | `product`, `category`, `product_manufacturer`, `property_group`, `customer`, `order`, `cms_page`, `landing_page`, `promotion`, `rule`, `sales_channel`, `payment_method`, `shipping_method`, `system_config`, `flow`, `mail_template`, `user`, `acl_role`, `integration` | what operators change by hand and ask about afterwards; each brings its translations, child entities and assignments |
| *Recorded without values* | `customer`, `customer_address`, `customer_recovery`, `order_customer`, `order_address`, `product_review`, `flow_sequence`, `newsletter_recipient`, `user`, `user_recovery`, `user_access_key`, `integration`, `system_config`, `app`, `webhook` | personal data or credentials in most fields |
| *Fields without values* | `email`, `first_name`, `last_name`, `title`, `company`, `department`, `street`, `additional_address_line1`, `additional_address_line2`, `zipcode`, `city`, `phone_number`, `birthday`, `remote_address`, `vat_ids`, `iban`, `bic`, `account_holder`, `customer_name`, `customer_comment`, `internal_comment`, `validation_data`, `maintenance_ip_whitelist` | personal fields that occur outside the entities above, including in plugin tables |
| *Recorded routes* | `api.extension.install`, `.uninstall`, `.activate`, `.deactivate`, `.update`, `.remove`, `api.action.cache.delete`, `api.action.indexing` | actions that change the shop without an entity write |
| Integrations | none | see Constraints |
| Retention | 90 days | |
| Dashboard card | shown | |

### Flow

```mermaid
%%{init: {'theme':'dark', 'flowchart': {'nodeSpacing': 55, 'rankSpacing': 70, 'padding': 18}, 'themeVariables': {'edgeLabelBackground': '#1e293b'}}}%%
flowchart TB
  %% AA: white text on fills >=4.5:1; bright borders >=3:1 on dark.
  %% ratios: sw green white ~5:1 · at blue white ~5.8:1 · d red white ~4.8:1
  classDef sw fill:#047857,stroke:#34d399,color:#ffffff;
  classDef at fill:#2563eb,stroke:#60a5fa,color:#ffffff;
  classDef d fill:#dc2626,stroke:#f87171,color:#ffffff,stroke-width:2px;

  subgraph SW["Shopware Admin API"]
    direction LR
    WRITE["Entity write<br/>by user or integration"]:::sw
    ROUTE["Recorded route<br/>or login"]:::sw
  end

  subgraph AT["FibAuditTrail"]
    direction LR
    SCOPE{"Entity recorded?<br/>Actor recorded?"}:::d
    MASK["Values or names only<br/>credentials never"]:::at
    TBL[("fib_audit_trail_entry")]:::at
    TASK["Cleanup task<br/>daily, by retention"]:::at
    ADMIN["Admin module<br/>entries and settings"]:::at
  end

  WRITE --> SCOPE
  ROUTE --> SCOPE
  SCOPE -->|"recorded"| MASK
  MASK --> TBL
  TASK -->|"delete expired"| TBL
  TBL --> ADMIN
  ADMIN -->|"lists and switches"| SCOPE

  style SW fill:#052e23,stroke:#10b981,color:#a7f3d0
  style AT fill:#172554,stroke:#3b82f6,color:#bfdbfe
```

## Constraints

- **Only chosen entities are recorded.** The trail starts with the entities operators
  ask about and grows by choice. An entity from an update or a plugin is not recorded
  until someone adds it, so no table nobody has looked at is recorded with values. The
  `fib_audit_trail_entry` entity itself cannot be chosen.
- **A chosen entity brings its dependants.** A product's history without its prices and
  translations answers half the question, and nobody would think to add
  `product_translation` by hand.
- **Lists are chosen, not typed.** Entities and routes are picked from what the shop
  knows. A free pattern records nothing when it is mistyped, and nobody notices.
- **Credentials are masked in code, not in settings** (B13). A setting someone can
  clear is no protection for an API key. The rule goes by name, so a credential stored
  under a name that says nothing about it is recorded like any other value; the lists
  *recorded without values* and *fields without values* are the answer for those.
- **An entity recorded without values needs no erasure** when the person it refers to
  is deleted; the entry then holds an ID that resolves to nothing. An entity recorded
  with values is the operator's choice and is bounded by the retention period.
- **Only administration actors.** Storefront and system writes are not admin activity.
  Integrations are opt-in per integration, because a sync integration writes orders of
  magnitude more than every human together and would bury their entries.
- **Routes are opt-in.** The administration saves entities through `api.action.sync`
  and polls several action routes; recording all of them would double every entity
  entry and add noise.
- **The old and new values come from the DAL change set**, requested for recorded
  entities only, so a write costs no second read of the entity.
- **Recording never blocks the business operation.** A lost entry costs one lookup; a
  failed order edit costs a customer contact. The failure is reported (B16) instead of
  swallowed.
- **No guarantee of completeness.** Of the database cascades only those named in B11 are
  recorded; other cascades, raw SQL and writes in a system context leave no entry. The
  trail is not evidence for an audit.
- **A delete leaves out assignments and search keywords** (B11). The number of
  assignments grows with the catalogue rather than with the record, and the shop rebuilds
  the keywords from the record itself.
- **Recorded values are not searchable.** Searching inside the JSON of every entry does
  not scale with the table; label, ID, user and field name answer "where is the entry".
- **The label costs one read per root entity and request**, because a child entity's
  change set does not contain its root's number or name. It is what makes an entry of a
  deleted record identifiable.
- **A customer's label is the customer number**, never the name or e-mail address; the
  default *fields without values* list keeps those out of labels in every entity.
- **Visibility follows the entity's read privilege** (B28). A trail readable by every
  viewer would show order or customer changes to users the shop keeps away from them.
- **The trail's own settings are always recorded** (B29). Switching recording off must
  leave a trace of who did it, and shortening the retention must not erase that trace
  (B20); these entries, user name included, therefore stay.
- **The editor privilege is not the only way to the settings.** They are stored in the
  system configuration, so a user or integration with Shopware's own write privileges on
  it can change them through the core system-config API, bypassing
  `fib_audit_trail.editor` (B18) and its validation. The plugin does not guard core
  routes; the change is still recorded (B29).
- **The *History* action exists on four detail pages.** Each is an administration
  override to carry across Shopware versions; every other entity is reached through
  the search and the entity filter.
- **A password confirmation is recorded, not skipped.** It is an ordinary password
  grant with a scope the caller chooses; skipping it would let anyone log in, or guess
  passwords, without a trace by sending that scope.
- **Entries cannot be written through the Admin API by any route** (B19), including
  clone and import, which run in system scope and pass the DAL's write protection.
- **Failed logins are bounded by Shopware's login rate limiter only.** Anyone can
  cause `login_failed` entries without an account; rejected attempts are not recorded,
  and the retention period clears the rest.
- **Draft versions are skipped** (B31). Editing an order clones it into a version; its
  clone would read as a wave of creates nobody made.
- **Administration state is never recorded** (B30). `user_config` changes with every
  resized column and is a dependant of `user`.
- **Cleanup deletes by date in the database, not entry by entry through the DAL.** A
  per-row delete cannot keep up with a busy shop's inflow.
- **`user_name` is stored on the entry.** A deleted user must not turn their entries
  anonymous; the name of an employee in a working log is the purpose of the log.
- **No import from other log plugins.** Their rows carry the personal values this
  plugin masks, in formats of their own.

## Verification

| ID | Test |
|---|---|
| B1 | `tests/Integration/EntityWriteRecordingTest.php::testCreateUpdateAndDeleteByAUserAreRecorded` · `::testDependantsOfARecordedEntityAreRecorded` |
| B2 | `tests/Integration/EntityWriteRecordingTest.php::testEntityNotOnTheListRecordsNothing` |
| B3 | `tests/Integration/EntityWriteRecordingTest.php::testIntegrationIsRecordedOnlyWhenSelected` · `::testIntegrationWithUserCountsAsIntegration` |
| B4 | `tests/Integration/EntityWriteRecordingTest.php::testSystemAndSalesChannelWritesAreNotRecorded` · the synchronous handler: — no test; to the code it is a write of the request like any other |
| B5 | `tests/Integration/EntityWriteRecordingTest.php::testChildEntityCarriesItsRoot` |
| B6 | `tests/Integration/EntityWriteRecordingTest.php::testRejectedWriteRecordsNothing` |
| B7 | `tests/Integration/EntityWriteRecordingTest.php::testUpdateWithoutChangeRecordsNothing` |
| B8 | `tests/Integration/RouteRecordingTest.php::testRecordedRouteIsStoredWithoutBody` · `::testOtherRouteRecordsNothing` · `::testCallRejectedBeforeAuthenticationRecordsNothing` |
| B9 | `tests/Integration/LoginRecordingTest.php::testSuccessfulLoginIsRecorded` · `::testFailedLoginOmitsTheUserName` · `::testPasswordConfirmationIsMarked` · `::testRateLimitedAttemptRecordsNothing` |
| B10 | `tests/Unit/ChangeListBuilderTest.php::testUpdateListsOldAndNewValues` · `tests/Integration/EntityWriteRecordingTest.php::testPartialJsonUpdateRecordsTheColumn` |
| B11 | `tests/Unit/ChangeListBuilderTest.php::testCreateAndDeleteListValues` · `tests/Integration/EntityWriteRecordingTest.php::testDeleteRecordsTheTranslationsTheDatabaseRemoves` · `::testDeleteRecordsTheSubtreeTheDatabaseRemoves` · `::testDeleteLeavesOutAssignmentsAndTheSearchIndex` |
| B12 | `tests/Unit/ChangeListBuilderTest.php::testNamesOnlyEntityAndFieldCarryNoValue` · `::testNamesOnlyFieldsMatchWhateverTheSpelling` · `::testRedeemedCodeKeepsTheCustomerNameOutByDefault` · `tests/Integration/EntityWriteRecordingTest.php::testCustomerNameChangeStoresNoValue` · `::testAssignmentOfAnEntityRecordedWithoutValuesCarriesNone` · `tests/Integration/SettingsRecordingTest.php::testChannelSettingNamesItsSalesChannel` |
| B13 | `tests/Unit/ChangeListBuilderTest.php::testCredentialFieldsAreMaskedWhateverTheSettings` · `::testCredentialKeysInsideJsonAreMasked` · `::testSystemConfigValueWithCredentialKeyIsMasked` · `tests/Unit/Subscriber/RequestSubscriberTest.php::testPathParametersAreMaskedCutAndFreeOfRouteDefaults` |
| B14 | `tests/Unit/ChangeListBuilderTest.php::testLongValueIsTruncated` · `tests/Unit/Subscriber/RequestSubscriberTest.php::testPathParametersAreMaskedCutAndFreeOfRouteDefaults` |
| B15 | `tests/Unit/ChangeListBuilderTest.php::testTechnicalFieldsAreSkipped` · `tests/Integration/EntityWriteRecordingTest.php::testAssignmentOfAnEntityRecordedWithoutValuesCarriesNone` |
| B16 | `tests/Integration/EntityWriteRecordingTest.php::testRecordingFailureKeepsTheWriteAndLogsAnError` · `tests/Integration/NestedTransactionTest.php::testFailedRecordingLeavesTheOuterTransactionUsable` |
| B17 | `tests/Integration/EntryApiTest.php::testEntriesAreFilteredAndPagedByOperationAndRoot` · `::testNextPagesModeCountsOnlyAFewPagesAhead` · `tests/Administration/entries-page.test.mjs` (next-page detection, count modes of the requests, page and page size changes, return to page 1 from an empty later page, late answers, user options loaded on first opening and retried after a failure) · `tests/Administration/entries.test.mjs` (filter criteria, user options, group summaries, change descriptions) · `tests/Administration/compatibility.test.mjs` (request errors, translated counts) · `tests/E2E/entries.test.mjs` (rendered list, expanded fields, numbered toggle names, paging and page size, entity ID filter, user options on opening; on 6.6 and 6.7) |
| B18 | `tests/Administration/browser-findings.test.mjs` (retention input) · `tests/E2E/settings.test.mjs` (retention saved and kept) · `tests/Integration/EntityWriteRecordingTest.php::testSettingsChangeAppliesToTheNextWrite` · `tests/Integration/SettingsApiTest.php` |
| B19 | `tests/Integration/EntryApiTest.php::testEntriesAreReadOnly` · `::testListingNeedsTheViewerPrivilege` |
| B20 | `tests/Integration/CleanupTaskTest.php::testExpiredEntriesAreDeleted` · `::testZeroKeepsEverything` · `::testOwnSettingsEntriesNeverExpire` |
| B21 | `tests/Integration/LifecycleTest.php::testDefaultsAfterInstall` · `tests/Unit/Service/DefaultSettingsTest.php::testPersonalFieldsAreRecordedWithoutValues` · `::testPersonalEntitiesAreRecordedWithoutValues` |
| B22 | `tests/Integration/LifecycleTest.php::testUninstallDropsTheTable` |
| B23 | `tests/Integration/EntityWriteRecordingTest.php::testEntryCarriesTheRootLabel` · `::testDeleteKeepsTheLabel` · `tests/Unit/LabelResolverTest.php::testMaskedFieldIsNeverTheLabel` · `::testMaskedFieldIsNeverTheLabelWhateverItsSpelling` |
| B24 | `tests/Integration/EntityWriteRecordingTest.php::testEntriesOfOneRequestShareTheOperationId` · `tests/Integration/EntryApiTest.php::testEntriesAreFilteredAndPagedByOperationAndRoot` |
| B25 | `tests/Integration/EntryApiTest.php::testSearchFindsByLabelIdUserAndField` · `tests/E2E/entries.test.mjs` (search field, by label) |
| B26 | `tests/Administration/entries.test.mjs` (quick-filter criteria) · `tests/Administration/compatibility.test.mjs` (current user on 6.6 and 6.7) · `tests/E2E/entries.test.mjs` (*Deletions only* with the record filter) · `tests/Administration/entries.test.mjs` (periods replace each other, start of a period) |
| B27 | `tests/Administration/browser-findings.test.mjs` (record caption) · `tests/E2E/history.test.mjs` (product and category) · the buttons on the customer and order detail pages: — no test; checked by hand in the browser, the suite seeds no customer or order |
| B28 | `tests/Integration/EntryApiTest.php::testEntryNeedsReadPrivilegeForItsRootEntity` · `::testRouteAndLoginEntriesNeedTheViewerPrivilegeOnly` · `::testSyncDeleteByCriteriaDoesNotRevealHiddenEntries` |
| B29 | `tests/Integration/EntityWriteRecordingTest.php::testOwnSettingsChangeIsRecordedWithValues` · `tests/Integration/SettingsRecordingTest.php::testPartlyFailedSaveIsStillRecorded` · `::testFailedSaveDoesNotLeakIntoALaterChange` · `::testTrailSettingChangedByAnUnselectedIntegrationIsRecorded` · `::testRenamingATrailSettingKeepsItsKeyAsLabel` · `tests/Integration/CleanupTaskTest.php::testOwnSettingsEntriesNeverExpire` |
| B30 | `tests/Integration/EntityWriteRecordingTest.php::testAdministrationStateIsNeverRecorded` |
| B31 | `tests/Integration/EntityWriteRecordingTest.php::testDraftVersionsAreRecordedWhenMerged` |
| B32 | `tests/Integration/EntityWriteRecordingTest.php::testSettingsSavedThroughTheApiAreRecordedWithoutValues` |
| B33 | `tests/E2E/dashboard.test.mjs` (rows, link to the record, absent when switched off) · `tests/Administration/dashboard.test.mjs` (criteria of the card) · `tests/Integration/SettingsApiTest.php::testDashboardCardShowsUnlessSwitchedOff` |
| B34 | `tests/Administration/dashboard.test.mjs` (interval, hidden tab, tab visible again, stop) |

## Open

- **Default lists.** The default *recorded entities* are a proposal derived from the
  Shopware modules, not from observed use. Which are missing, which are too many?
- **Setting values.** `system_config` is recorded without values by default, because
  values include API keys and B13 recognises one only by the words in its key. A
  per-key rule would show "from what to what" for harmless settings.
- **Free-form columns of dependants.** Flow actions, payment validation data and the
  maintenance IP list are masked by default. Still recorded with values, left to the
  operator's lists: `order_line_item.payload`, `document.config`, refund `reason`,
  promotion codes, and `custom_fields` in general.
- **Retention.** 90 days is a proposal.
- **List performance on large tables.** The list counts only a few pages ahead and
  groups over an index, but still reads every matching entry. Measured at 300,000 entries
  on MariaDB 10.11: under 0.1 s unfiltered for an administrator, about 0.4 s for a user
  who sees only part of the trail, about 0.65 s when that user also filters on a common
  entity. Not measured on MySQL.
- **Shopware 6.7.** Checked by hand in the browser on 6.7.9 with a user in UTC. The date
  filters with a user in another time zone and the history action on an order are
  unchecked there.
