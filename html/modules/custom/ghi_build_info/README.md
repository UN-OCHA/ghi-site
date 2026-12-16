# GHI Build Information

Optional metadata-only test harness for the shared prototype adapter. This does
not replace the existing production prototype readers, change page layouts,
read measurement values, or enable ActivityInfo-backed public rendering.
It is not added to the exported module list; re-enable it after a configuration
import if necessary.

## Local Setup

Run from the repository root with Node.js 22+ and the local Drupal stack running:

```bash
node scripts/activityinfo/export-build-info.mjs \
  --env .docksal/docksal-local.env \
  --output private/activityinfo/build-info-snapshot.json
fin drush pm:enable ghi_build_info -y
fin drush ghi-build-info:load /var/www/private/activityinfo/build-info-snapshot.json
```

The exporter uses `ACTIVITYINFO_TOKEN`. By default it discovers accessible
databases whose names contain `Country Module`; use repeated `--database ID`
arguments for an explicit subset. `ACTIVITYINFO_DATABASE` is not used as a
default because this test needs multiple country modules, not just one database.

Keep the snapshot outside the `html/` document root, in the Git-ignored
`private/` directory. New directories are private and the output file is mode
`0600`. Never commit tokens, live snapshots, or authenticated browser sessions.
Only synthetic fixtures belong in this module's test directory.

Open `/admin/reports/ghi-build-info` as an administrator or a user granted the
restricted `inspect build information` permission. Select a provider and source,
then **Inspect**. For the legacy provider, enter the Fabric plan ID, not the
Drupal base-object entity ID. Select a definition and use **Inspect** again.

The main view shows attachment setups, figures with plain use/level/unit labels,
shared reporting calendars and applicable breakdowns. Where a setup has several
reporting/breakdown contexts, choose the context separately. It does not create
another prototype just because its calendar differs. Setups in use appear first;
unused templates have no invented calendar or breakdown model.

Source model codes, physical field identities, plan links, full entity-type
inventory, hashes and source-wide diagnostics are in the closed **Debugging
details** section. Its source-wide warnings can concern an unselected setup.
Inspect does not refresh the ActivityInfo snapshot or save page configuration.

## Read API

Both providers return the same `BuildInfoCatalog` and `AttachmentDefinition`
objects through `ghi_build_info.manager`. Select the provider explicitly:

```php
$manager = \Drupal::service('ghi_build_info.manager');
$catalog = $manager->getCatalog('activityinfo', $activityinfo_database_id);
// For existing prototypes: getCatalog('legacy', $fabric_plan_id).
foreach ($catalog?->getDefinitions() ?? [] as $definition) {
  $options = $definition->getFieldOptions('planning');
  $field = $definition->resolveField('planning.in_need');
  $metadata = $definition->toArray();
  foreach ($catalog->getContexts($definition->id()) as $context) {
    $calendars = $catalog->getCalendars($context['id'], 'needs.in_need');
    $breakdowns = $context['breakdowns'];
  }
}
```

Inject the manager when adding real consumers. There is deliberately no silent
fallback between providers or automatic plan-to-database routing. The source
plan link, if present, is evidence for review, not a verified Fabric crosswalk.

`getFields()` includes missing bindings with `available = FALSE`;
`getFieldOptions()` excludes them. Planning, monitoring, and needs-snapshot
roles have distinct keys. Source codes without an approved semantic mapping
retain provisional `source_*` roles; this does not approve their Fabric mapping.
Shared definitions contain fields and type/applicability only, not schedules,
source bindings or diagnostics. Contexts hold attachment routing, field-to-calendar
references and breakdown capabilities. A null capability is unknown; an empty
list is explicitly empty, not permission to invent a default.

`$catalog->toArray()` returns only the HA-facing projection.
`$catalog->getDebugInfo()` returns source evidence, including the sanitized
source snapshot. With a definition ID it filters the original profiles for that
field set and omits the large raw snapshot. Physical field IDs remain scoped to
their database and form in that evidence, never assumed globally unique.

The legacy adapter calls the existing corrected prototype query and preserves
original field indexes and canonical metric aliases in private resolution data;
raw field definitions remain available through debugging.
Ambiguous aliases return `NULL`; an exact namespaced key is unambiguous. It
does not manufacture missing legacy period models or dimension models.

Command-line inspection uses the same service:

```bash
fin drush ghi-build-info:sources
fin drush ghi-build-info:show activityinfo DATABASE_ID
fin drush ghi-build-info:show legacy FABRIC_PLAN_ID
fin drush ghi-build-info:show activityinfo DATABASE_ID --definition=DEFINITION_ID
fin drush ghi-build-info:show activityinfo DATABASE_ID --include-debug
```

## Synthesis And Cache

`scripts/activityinfo/export-build-info.mjs` retrieves database/form schemas and
explicitly projected configuration rows. Attachment projections contain IDs and
selected models, units and time methods, never attachment titles, contacts or
entered metric values. Typed reference arrays come from source records; no
human-readable reference labels are parsed. POST is used only for the read-only
`query/rows` endpoint. Ambiguous forms/field identities and invalid reference
targets stop the export instead of choosing a guessed match.

`ActivityInfo/SnapshotCompiler.php` supports V1 typed metric/model membership
and V2 final-value code sets. An explicitly empty V2 set remains empty. Internal
source profiles preserve model selections, units, methods and original bindings.
`CatalogBuilder.php` projects those into shared field sets and separate contexts.
Source model identities and calendar/breakdown choices are not part of field-set
identity. Different units, scope, field meanings, applicability or legacy index
resolution remain meaningful differences. Source bindings are retained separately
for debugging, not discarded when equivalent field sets are shared.
V1 project scope is identified by `USERLEVEL=LP`; V2 also supplies `EFORM_LP`.
Project and coordination metrics never share one field key.

Period groups are resolved per data form internally, then equivalent calendars
are stored once with per-field applicability. Interval periods and as-of moments
stay distinct; empty groups remain empty. All configured metric and
dimension fields are also checked against their physical source form, including
those not selected by any attachment. Missing fields are diagnosed, never
matched heuristically by label or a similar-looking field code.

`ActivityInfo/SnapshotRepository.php` stores sanitized source arrays, not PHP
object graphs or Drupal entities, in the existing permanent
`cache.hpc_remote_data_cache` bin under `ghi_build_info:activityinfo:*` keys.
Ordinary Drupal cache rebuilds preserve them. Load validates all modules before
replacing any cached snapshot. Catalogs are compiled from the source snapshot
and memoized only for the current request. Refresh is explicit: rerun the
exporter and the load command. The new source inventory replaces the previous
one; removed sources are no longer selectable.

This development fixture path is separate from the remote-response refresh
queue. It does not establish a production freshness, invalidation, authorization
or publication policy.

## Boundaries

- ActivityInfo `available` means a source field physically exists, not that a
  Fabric fact binding has been verified or any value exists.
- Source IDs are not relabeled as Fabric IDs. Development field-set IDs hash
  projected field semantics and private legacy resolvers, not model selections.
  Contexts and calendars have separate inspection identities. These are not
  production logical keys; the pipeline contract requires stable registered keys.
- Units, aggregation behavior, inheritance and source publication may require
  further pipeline metadata. Unknown roles/capabilities remain explicit.
- Unassigned model previews are partial templates, not evidence that a plan
  actually uses the model or any particular reporting schedule.
- This module is not a value reader and does not change existing block forms,
  saved block configuration, plan-level source selectors, exports or public
  page rendering. A first consumer can use the shared field API for selector
  tests before real Fabric bindings are approved.
- The pipeline contract remains the draft in
  `docs/activityinfo-v2-fabric-build-metadata.md`. A future Fabric provider can
  join the same service boundary without importing metadata entities. This
  direct ActivityInfo snapshot provider is only a development bridge.

## Checks

```bash
node --test scripts/activityinfo/export-build-info.test.mjs
fin exec vendor/bin/phpunit --no-coverage html/modules/custom/ghi_build_info/tests/src/Unit
fin exec vendor/bin/phpcs --standard=phpcs.xml html/modules/custom/ghi_build_info --extensions=php,yml,css
```
