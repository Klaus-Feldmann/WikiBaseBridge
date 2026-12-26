# WikiBaseBridge (WBB) 1.0.0-alpha.3

A standalone MediaWiki extension for retrieving, storing and presenting Wikidata data. Neither SemanticWikiSchema nor Wikibase Client is required.

- Durable local storage for Wikidata items, properties, lexemes, forms and senses; retains confirmed data when Wikidata is unreachable.
- Local page-to-entity associations and lookup via the configured source wiki.
- Native parser functions `#property`, `#statements` and `#wbb-wikidata`; the first two are provided only without Wikibase Client.
- With Scribunto: `mw.wbb` and a compatible `mw.wikibase` implementation when Wikibase Client is not installed.
- Language links, Wikidata links and stored-state diagnostics. Native Action API: `wbbwikidatastatus` and `wbbproperties`.
- SemanticWikiSchema can optionally use WBB as a data source; SWS owns its own schema bindings, field policies and exports.

## Changes in 1.0.0-alpha.3

- Read-only `wbbwikidatastatus` now includes `source.namespacePolicy.automatic` and `.explicit`, each with the actual `configured` value (`null` for defaults) and `effective` list of registered namespace IDs allowed by the same association policy used at runtime.
- Page lookups include `lookup.namespaceId`, `automaticAllowed` and `explicitAllowed`. These indicate namespace permission, not the presence of a Wikidata item or an explicit selector. Direct Wikidata ID lookups are unaffected.
- UserAI's existing `wbb-get-wikidata-status` forwards these additional fields without changes. No new parameters, network requests, database changes or changes to association policy. Replace the extension files; no database update is required.

Native MediaWiki 1.47 / SQLite verification: 32 checks passed across default, custom, empty and module-only policies, plus 2 checks of the unchanged UserAI 0.6.0-alpha.11 native tool forwarding source and page fields. The installed alpha.3 instance on AufEinWort (MediaWiki 1.47 / MariaDB) was checked through the read-only status API on 2026-12-26: a stored item association was available with no recorded parser errors, and a module namespace correctly reported automatic lookup disabled and explicit lookup permitted. This confirms those production behavior checks, not a fresh remote connection or the full test matrix.

## Changes in 1.0.0-alpha.2

- Match native Wikibase EntityAccessor whitespace normalization for Lua `mw.wikibase.getEntity`, `entityExists`, `getAllStatements` and `getBestStatements` (PHP `trim()` default characters). Internal whitespace, strict ID validation and the `mw.wbb` interface are unchanged.
- Fixes the nil entity error triggered by comma-separated IDs containing a space in the unchanged Wikipedia WikidataChart module.
- No database schema, stored data, configuration or dependency changes from alpha.1. Replace the extension files; no database update is required for this change.

The alpha.2 native regression test used fresh MediaWiki 1.47 / SQLite and Scribunto Lua 5.1: all 15 existing integration assertions passed, including added whitespace, lexeme, missing object and source-outage checks. Production verification covers selected functions; the complete compatibility matrix of existing Wikidata Lua modules has not been tested.

## Installation

MediaWiki 1.47 or newer, PHP 8.3 or newer. Install into `extensions/WikiBaseBridge` and add to LocalSettings.php:

```php
wfLoadExtension( 'WikiBaseBridge' );
```

Run from the MediaWiki installation directory:

```sh
php maintenance/run.php update
php maintenance/run.php rebuildLocalisationCache --force
```

Scribunto is optional for Lua functionality. WBB does not install a local Wikibase repository. Integration with an existing local repository or client is not yet qualified in this release.

## Configuration

Defaults are declared in extension.json. Override only as required:

| Setting (prefix `$wgWikiBaseBridge`) | Default | Purpose |
|---|---|---|
| LocalSiteId | null | Optional local identity |
| WikidataSourceSite | dewiki | Source site for automatic title resolution |
| WikidataAutoNamespaces | null | Automatic associations (main namespace by default) |
| WikidataExplicitNamespaces | null | Explicit associations (all registered nonnegative namespaces by default) |
| WikidataRefreshInterval | 0 | On-demand revalidation of confirmed objects, seconds; zero disables |
| WikidataMissingRefreshInterval | 0 | On-demand revalidation of confirmed absence, seconds; zero disables |
| WikidataRetryDelay | 3600 | Minimum on-demand retry delay after failure, seconds |
| WikidataRefreshOnPageSave | true | Background revalidation after saving an associated page |

A zero interval does not cause repeated network requests. Previously confirmed data is not erased by failed requests. The diagnostic API reads recorded data rather than triggering requests.

## Migration from the bundled SchemaBaseBridge 1.0.0-alpha.3

Use SemanticWikiSchema 1.0.3 or newer; do not activate both bridges. Back up the database and settings. Drain old `swsbaseWikidataRefresh` jobs with the old installation first. Replace the old loader with `wfLoadExtension( 'WikiBaseBridge' );` and rename existing `$wgSWSBaseBridge…` settings to `$wgWikiBaseBridge…`, preserving values. Run the native MediaWiki updater. It renames the four `swsbase_wikidata_*` tables to `wbb_wikidata_*` in place. Persisted column names and page property keys are preserved; no duplicate tables or data fetch are needed. SWS 1.0.3 retains its established SWS-specific API and parser function `#sws-wikidata`.

## Verification

Native MediaWiki 1.47 / SQLite tests: fresh standalone installation, four-table migration with exact row comparison, Scribunto Lua 5.1, source outage and retained data, language links, parser functions, unchanged Wikipedia module behavior, diagnostics and cache invalidation; optional SWS 1.0.3 integration and Class. MariaDB/PostgreSQL migration execution and active Wikibase Client/Repository integration are not yet qualified. The installed alpha.3 instance on AufEinWort (MediaWiki 1.47 / MariaDB) was checked through the read-only status API on 2026-12-26: a stored item association was available with no recorded parser errors, and a module namespace correctly reported automatic lookup disabled and explicit lookup permitted. This confirms those production behavior checks, not a fresh remote connection or the full test matrix.

Software design: Klaus Feldmann / AufEinWort. Programming: ChatGPT/Sophos.

[Project repository](https://github.com/Klaus-Feldmann/WikiBaseBridge) · [GPL-2.0-or-later](COPYING)
