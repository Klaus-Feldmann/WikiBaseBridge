# Native secondary-data regression

Use a **disposable** MediaWiki 1.47 SQLite wiki with its SQLite data directory under `wbb-alpha4/`, Scribunto/Lua, and WBB installed. Never run this script against production. The fixture writes synthetic Wikidata rows, disables the source via a recorded synthetic outage for an hour, and creates/revises fixture pages. Configure `$wgJobRunRate = 0`, `$wgWikiBaseBridgeWikidataRefreshOnPageSave = false`, and `$wgUseParsoidLinksUpdate = true` (repeat from a fresh database with `false` for classic parser). Configure an existing admin via `WBB_TEST_ADMIN`. Run core install/update before tests. Do not run `wbbWikidataRefresh` jobs during this offline test.

From the test wiki directory, with `CONF` set to the absolute fixture LocalSettings.php and `TEST` set to the absolute path of secondary-data-regression.php:

```sh
export WBB_DISPOSABLE_FIXTURE=1 WBB_TEST_ADMIN=EtymologyAdmin
phase() { WBB_TEST_PHASE="$1" php maintenance/run.php eval --conf "$CONF" <<< "require '$TEST';"; }
jobs() { php maintenance/run.php runJobs --type "$1" --maxjobs 30 --conf "$CONF"; }
phase seed
jobs CategoryCountUpdateJob
phase verify-count
phase refresh
jobs refreshLinksPrioritized
export WBB_EXPECT_FIXED=1
phase verify
jobs CategoryCountUpdateJob
phase verify-count
phase remove
jobs refreshLinksPrioritized
phase verify-remove
phase stale
jobs refreshLinksPrioritized
phase verify-stale
php maintenance/run.php showJobs --group --conf "$CONF"
```

The initial `seed` reports the persisted memberships after save. For Parsoid, they can remain stale until the native jobs run. On alpha.3 the explicit associations and newly available data stay in the category even after job processing. On alpha.4 the `verify` phase expects all four fixture pages to be absent from the maintenance category, without edits or RPL. `verify-remove` checks that removing an explicit assignment restores the category. `stale` checks a newer revision and unchanged selector; its queue output should contain only one WBB-triggered refresh job, which is obsolete. There should be no further WBB-triggered refresh job after processing. Initial category count jobs are drained before removal jobs so the native category row exists; out-of-order core counter jobs can otherwise leave incorrect totals independent of membership.


# Native page-move regression (1.0.1)

Use a disposable MediaWiki 1.47 SQLite wiki under `work/wbb-101/`, with Scribunto and a configured local admin. Disable save-triggered remote refreshes and keep job processing manual as above. The test seeds synthetic Wikidata objects and records an offline fixture outage. Run the same script on 1.0.0 first: `move` must fail at the automatic selector assertion, reporting the old title. Run on a separate fresh fixture with 1.0.1 and with each link-update parser:

```sh
export WBB_DISPOSABLE_FIXTURE=1 WBB_TEST_ADMIN=EtymologyAdmin
# CONF and TEST are absolute paths to the fixture settings and page-move-regression.php.
phase() { WBB_TEST_PHASE="$1" php maintenance/run.php eval --conf "$CONF" <<< "require '$TEST';"; }
phase seed
php maintenance/run.php runJobs --type CategoryCountUpdateJob --maxjobs 100 --conf "$CONF"
phase move
php maintenance/run.php runJobs --type refreshLinksPrioritized --maxjobs 100 --conf "$CONF"
phase verify
```

To test upgrade reconciliation, copy the failed 1.0.0 fixture database and job queue to another disposable directory, load 1.0.1 there, run `phase upgrade`, drain the native link jobs and run `phase verify`. The test checks that the original stored category and old selector are present before synchronization and absent afterwards. This is a targeted synchronization test, not a bulk repair or remote connectivity test. Superseded jobs for old titles can be discarded by core after page moves.


# Search descriptions (1.0.2)

In a disposable MediaWiki 1.47 SQLite wiki under `work/wbb-102/`, with save-triggered remote refreshes disabled, run `search-description-regression.php` with `WBB_DISPOSABLE_FIXTURE=1`, first `WBB_TEST_PHASE=seed` and then `WBB_TEST_PHASE=verify`. It seeds synthetic source records and a local SHORTDESC page property (without requiring ShortDescription); verifies the Action API, native prefixsearch generator, REST search hook, client flag and unchanged source/queue state. To test denied reads, configure `$wgGroupPermissions['*']['read']=false` and `$wgGroupPermissions['user']['read']=true` in the same disposable fixture, then run `WBB_TEST_PHASE=private`. Do not use a production database.
