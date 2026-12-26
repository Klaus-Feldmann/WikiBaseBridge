# WikiBaseBridge 1.0.0-alpha.3

First public alpha release of the independent WikiBaseBridge extension. This release consolidates the privately tested alpha.1–alpha.3 builds.

- Standalone access to Wikidata with persistent storage of confirmed objects, page-to-entity associations and source failure/absence evidence.
- Read-only parser functions and supported Scribunto compatibility functions for existing Wikidata-oriented wiki content; direct `mw.wbb` API.
- Read-only native Action API diagnostics for stored data and effective automatic/explicit namespace policy.
- Optional SemanticWikiSchema and User AI integrations; neither is required for WBB. Existing local Wikibase Client/Repository integration is not yet qualified. WBB is not a full Wikibase replacement.
- Migration from the bundled SchemaBaseBridge: native updater renames the four existing cache/association/source tables in place. See README for the required SWS version, configuration changes and job-draining steps. Do not load both bridges.
- MediaWiki 1.47+, PHP 8.3+. Run the native updater and rebuild the localisation cache on first installation. No database update is necessary when upgrading from WBB alpha.1 or alpha.2.

Verification: native isolated MediaWiki 1.47/SQLite tests covered fresh installation, migration with exact row comparison, Lua compatibility and namespace policy. Selected production read-only diagnostics on MediaWiki 1.47/MariaDB verified on 2026-12-26. Full MariaDB/PostgreSQL migration execution and coexistence with a local Wikibase remain unqualified. Alpha software; back up database and configuration before installing or upgrading.
