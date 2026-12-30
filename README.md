# WikiBaseBridge (WBB) 1.0.2

A standalone MediaWiki extension for retrieving, storing and presenting Wikidata data. Neither SemanticWikiSchema nor Wikibase Client is required.

- Durable local storage for Wikidata items, properties, lexemes, forms and senses; retains confirmed data when Wikidata is unreachable.
- Local page-to-entity associations and lookup via the configured source wiki.
- Native parser functions `#property`, `#statements` and `#wbb-wikidata`; the first two are provided only without Wikibase Client.
- With Scribunto: `mw.wbb` and a compatible `mw.wikibase` implementation when Wikibase Client is not installed.
- Language links, Wikidata links and stored-state diagnostics. Native Action API: `wbbwikidatastatus` and `wbbproperties`.
- SemanticWikiSchema can optionally use WBB as a data source; SWS owns its own schema bindings, field policies and exports.

## Release 1.0.2

- Read-only Wikidata search-description fallback for pages with a confirmed local WBB association, including pages without SWS Subjects. The description is read in the wiki content language from the stored canonical entity, with no external requests, new cache rows, jobs or duplicate description storage.
- Native REST search description hook fills otherwise unclaimed descriptions, respects published SHORTDESC and does not enrich non-public pages in shared search responses. It does not replace active Wikibase Client's native provider.
- `action=query&prop=wbbdescription` supplies the raw fallback as `wbbdescription` on each authorized page (including with `generator=prefixsearch`, `generator=search` and redirect resolution). The separate property coexists with `prop=description` from other extensions. Optional clients detect the API via `wgWBBSearchDescriptions`.
- SWS 1.0.6 uses this only after its existing processed description and native description. No schema, settings, page edit or links rebuild is needed for already stored Wikidata descriptions.

Offline native MediaWiki 1.47 / SQLite tests passed for automatic/explicit selectors, disabled, missing, redirect and missing-language cases, native prefix search, Action API, REST hook, local overrides, access checks and unchanged source/job state. On 30 December 2026, the AufEinWort administrator confirmed the search fallback and immediate SWS description precedence with WBB 1.0.2 and SWS 1.0.6 on the production MediaWiki 1.47 / MariaDB installation. No links refresh or reindex was needed. Full database coverage and live standalone REST endpoint testing remain outside this verification.

## Release 1.0.1

- Automatic associations now always follow the **current local page title** and configured source site, including after a page move. A previously confirmed automatic lookup no longer anchors the old title to the local page ID. Explicit Q-ID, source-title and disabled selectors remain unchanged on moves.
- Existing mismatched automatic selectors are corrected when the page is processed by a native links update (e.g. RPL) or saved. The normal WBB reconciliation path updates affected secondary data. No global migration, schema change, new parameter or manual clearing of source data is required. Review older intentionally renamed pages before a bulk update; explicitly declare their verified Q-ID or source title if different from the current local title.
- Native offline MediaWiki 1.47 / SQLite regression: reproduced the old selector with 1.0.0; 1.0.1 passed native page moves with and without redirects, stored and current selectors, explicit Q-ID/source-title/disabled selectors, reconciliation of prior moves, and tracking-category removal with both Parsoid and classic links-update parsers. The existing secondary-data regression assertions also passed with both parsers. The AufEinWort administrator confirmed recovery of affected moved pages after the update and targeted RPL on 30 December 2026.

Upgrade from 1.0.0: replace the extension files, restart persistent PHP and job workers, and perform a targeted native links update on previously affected pages. No database update is necessary.

## Release 1.0.0

The regular release retains the tested alpha.4 implementation without functional changes. Its supported scope is standalone Wikidata access, persistent storage, page associations, tracking-category reconciliation and the documented parser, Lua and diagnostic interfaces. It is not a full Wikibase replacement. Existing local Wikibase Client/Repository coexistence and full MariaDB/PostgreSQL migration coverage remain unqualified.

The alpha.4 correction was verified on MediaWiki 1.47 with both link-update parsers in isolated SQLite fixtures and on AufEinWort with MariaDB: the RDF example resolved to Q54872, its saved parser evidence used the corrected source title, and its stale tracking category was absent. For an existing alpha.4 installation, replace the extension files, rebuild the localisation cache and restart persistent PHP/job processes. No database update, configuration change or full links rebuild is needed.

## Changes in 1.0.0-alpha.4

- A changed published page selector or changed confirmed source data now invalidates the parser/HTML cache **and** schedules a native, non-recursive `refreshLinksPrioritized` job for affected pages. This reconciles categories and other secondary page data even when Parsoid parsed a Wikidata-dependent template before the new selector became available (e.g. Normdaten and a renamed local article).
- The native job is tied to the current revision, uses a fresh parse, is deduplicated by MediaWiki, and does not change page content or force a Wikidata revalidation. Initial implicit automatic associations and unchanged selectors/source results do not enqueue a WBB link refresh. RPL, SWS and UAI are not required. No database or configuration changes.
- Native isolated MediaWiki 1.47 / SQLite regression: reproduced stale memberships with alpha.3 and Parsoid; alpha.4 reconciles explicit source-title and Q-ID assignments, newly confirmed source data, and removal of an explicit assignment. Classic parser also verified, including automatic same-title resolution. Superseded jobs do not overwrite newer revisions; unchanged associations do not enqueue another WBB link job. With category-count jobs processed after the initial category rows exist, native counts match membership. The regression does not modify MediaWiki's asynchronous counter logic; existing stale secondary data is not swept on installation. On 2026-12-28, the AufEinWort administrator reported successful production checks on MediaWiki 1.47 / MariaDB: the stale category disappeared after a null edit of Resource Description Framework (RDF), and an explicitly associated renamed page was removed from its maintenance category on save. This confirms those selected operational cases, not the full MariaDB regression matrix.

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

## Usage: page associations

WBB resolves the current local page automatically against the configured source wiki (default `dewiki`), using its source page title / Wikidata sitelink, **not** a Wikidata label. The initial automatic policy is main namespace only. Explicit association is allowed in registered regular namespaces by default. Insert at most one distinct selector in the page wikitext (preferably before templates that consume Wikidata):

```wikitext
{{#wbb-wikidata:|Resource Description Framework}}
```

Use a different source-wiki title when the local page has been renamed, for example `Resource Description Framework (RDF)`.

```wikitext
{{#wbb-wikidata:Q54872}}
```

Use a verified explicit Q-ID to identify the matching Wikidata item directly. The item need not have any Wikipedia article or source-wiki sitelink. The local page title is independent, and WBB does not create external sitelinks.

```wikitext
{{#wbb-wikidata:||0}}
```

Disable automatic assignment for this page. This does not suppress tracking categories authored by independent templates. The examples are alternatives, not multiple selectors for the same page. With SemanticWikiSchema and WBB installed, `#sws-wikidata` delegates to the same registration function; no SWS entity is required for WBB's page association.

After a changed assignment, let the MediaWiki job queue process `refreshLinksPrioritized` and any resulting `CategoryCountUpdateJob` jobs. Do not expect category membership to be corrected synchronously on the initial save. Already stale categories from earlier versions can require a separate native links refresh (e.g. RPL).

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
