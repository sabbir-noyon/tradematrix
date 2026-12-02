# WordPress and WooCommerce integration tests

Run the suite from the repository with PowerShell 7 and an established synthetic WooCommerce 11.3.1 test lane. The lane supplies its own x64 PHP 8.3 or newer, site-local PHP configuration, loopback WordPress and MariaDB, and the pinned WP-CLI 3.0.1 PHAR from the enclosing runtime downloads directory. Activate WooCommerce and TradeMatrix before running this suite, start TradeMatrix with pricing configuration disabled, and make a database snapshot.

The fixtures use the synthetic administrator `lane_admin`, shop manager `phase0b_shop_manager`, customer `phase0b_customer`, and WooCommerce products `p0b-simple` and `p0b-blue`. The expected currency is USD with two decimals. Use a local site with WordPress HTTP and PHP mail suppression.

```powershell
& ./tests/Integration/Run.ps1 -LaneRoot $laneRoot -EvidenceDirectory $newEvidenceDirectory
```

Pass the full path to one test lane and a new evidence directory outside the repository. The suite temporarily deactivates and then reactivates TradeMatrix through WP-CLI. Schedule it separately from other work that changes the same site's rules, configuration, or activation state. Rules created by the suite are archived after successful checks. The site retains the rules and durable receipts.

The suite checks WordPress REST dispatcher permissions, canonical input and full rule storage, optimistic versions, idempotent replay, configuration and native product price behavior, and data retention through activation. Two writer processes and an independent pinned reader overlap to check the concurrent-version outcome and the old and new aggregate views. Separate constraint failures after staging complete aggregate and receipt writes verify rollback.

Lifecycle checks skip WooCommerce in one WP-CLI process to verify the dependency notice and route gating. A process-local role ownership filter exercises the managed role collision detector. The suite invokes WordPress uninstall dispatch and compares table row content, role definitions, activation status, and native prices for default retention. It preserves plugin files and merchant data.

Test evidence stays in the supplied local directory. If the run fails, inspect the failed stage's log and the actual activation and fixture state before rerunning.
