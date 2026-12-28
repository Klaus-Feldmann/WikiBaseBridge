# WikiBaseBridge 1.0.0

Regular release of the standalone WikiBaseBridge, retaining the tested 1.0.0-alpha.4 implementation unchanged. The version metadata and documentation are updated; there are no functional, database, configuration, permissions or dependency changes from alpha.4.

The previous fix reconciles affected secondary page data after a changed Wikidata association or confirmed source-data change via native, revision-guarded, non-recursive link-update jobs. Alpha.4 was tested with native MediaWiki 1.47, SQLite, both Parsoid and the legacy parser, and selected production behavior on AufEinWort (MariaDB). The production RDF association, parser lookup and cleared tracking category were independently confirmed through UAI. The full database-migration matrix and integration with active Wikibase Client/Repository remain outside the verified scope. WBB is not a complete Wikibase implementation.

Upgrade from alpha.4: replace extension files, run `php maintenance/run.php rebuildLocalisationCache --force`, and restart persistent PHP/job processes. No database update required. Existing stale secondary data is not swept by installation alone.

# WikiBaseBridge 1.0.0-alpha.4

Fixes stale secondary page data after a changed Wikidata association or confirmed source-data change. The existing cache invalidation now also queues a native revision-guarded, non-recursive `refreshLinksPrioritized` job for affected pages. No new job class, tables, configuration, permissions or dependencies. No forced Wikidata revalidation or new content revision. No global repair of stale memberships on installation.

Tested in isolated MediaWiki 1.47 / SQLite with synthetic stored data, Scribunto and both Parsoid and legacy links-update parsers. The alpha.3 Parsoid regression was reproduced before applying the fix. Q-ID and source-title selectors, newly available data, removal, unchanged selectors and superseded revisions were checked. Native category membership and counts agreed when the initial count jobs ran before reconciliation. Native asynchronous counters can temporarily diverge (or retain a wrong count if delete jobs run before a category row is first inserted); this release does not alter that core behavior. On 2026-12-28 the AufEinWort administrator reported successful selected production checks on MediaWiki 1.47 / MariaDB: null-edit recovery of the RDF page and automatic category reconciliation for an explicitly associated renamed page. Full MariaDB regression coverage remains outstanding.

Upgrade from alpha.3: replace extension files and run `php maintenance/run.php rebuildLocalisationCache --force`. No database update required. Keep normal job processing enabled. See README for assignment examples.

# WikiBaseBridge 1.0.0-alpha.3

First public alpha release of the independent WikiBaseBridge extension. This release consolidates the privately tested alpha.1–alpha.3 builds.

- Standalone access to Wikidata with persistent storage of confirmed objects, page-to-entity associations and source failure/absence evidence.
- Read-only parser functions and supported Scribunto compatibility functions for existing Wikidata-oriented wiki content; direct `mw.wbb` API.
- Read-only native Action API diagnostics for stored data and effective automatic/explicit namespace policy.
- Optional SemanticWikiSchema and User AI integrations; neither is required for WBB. Existing local Wikibase Client/Repository integration is not yet qualified. WBB is not a full Wikibase replacement.
- Migration from the bundled SchemaBaseBridge: native updater renames the four existing cache/association/source tables in place. See README for the required SWS version, configuration changes and job-draining steps. Do not load both bridges.
- MediaWiki 1.47+, PHP 8.3+. Run the native updater and rebuild the localisation cache on first installation. No database update is necessary when upgrading from WBB alpha.1 or alpha.2.

Verification: native isolated MediaWiki 1.47/SQLite tests covered fresh installation, migration with exact row comparison, Lua compatibility and namespace policy. Selected production read-only diagnostics on MediaWiki 1.47/MariaDB verified on 2026-12-26. Full MariaDB/PostgreSQL migration execution and coexistence with a local Wikibase remain unqualified. Alpha software; back up database and configuration before installing or upgrading.
