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
