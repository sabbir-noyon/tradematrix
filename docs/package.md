# Building and verifying an internal candidate

Use a clean Git checkout, 64-bit PHP 8.3 or later with mysqli and zip, and a verified local Composer PHAR. Rebuild and verify the committed merchant assets before packaging. Use a new output folder outside the checkout with an existing parent.

```sh
php tools/build-package.php --composer=/path/to/composer.phar --output=/path/to/new-output
```

The builder stages the selected file bytes from the committed Git tree. The archive command uses its own Git line-ending settings so the host checkout conversion does not alter the shipped LICENSE or source bytes. Its allowlist covers the plugin entry point, uninstall handler, PHP sources, required styles and scripts, committed merchant assets, Composer configuration, product documentation and the project LICENSE. It generates the runtime autoloader offline with Composer scripts and plugins disabled. Composer's runtime license notice travels with its generated files. The build checks the exact Composer file set and screens packaged content for private fixture markers and common credential formats without printing matching values. Runtime dependencies added to the lockfile require a packaging and license update.

The ZIP has a single `tradematrix/` folder. Stable entry order, stored bytes, permissions and timestamps make repeated builds reproducible with the same committed inputs, PHP ZIP implementation and verified Composer PHAR. The separate `manifest.json` records source commit, plugin version, Composer provenance, archive SHA-256 and the size and SHA-256 of every entry. Compare two builds and verify each extracted file against its manifest. Preserve a failed build directory for diagnosis and use a fresh output folder for the next attempt.

## Install and verify the candidate

1. Compare the ZIP SHA-256 with the supplied manifest. In Windows PowerShell use `Get-FileHash -Algorithm SHA256 -LiteralPath "path-to-zip"`. On Linux use `sha256sum path-to-zip`. Verify a new candidate separately even when its plugin version matches an earlier archive.
2. Use an isolated single-site WordPress installation with active WooCommerce, 64-bit PHP with mysqli/mysqlnd and a writable MariaDB 10.11 or later InnoDB primary. Check the tested combinations in the [README](../README.md). Preserve a copy of the site database and files before replacing any existing installation.
3. Choose **Plugins → Add Plugin → Upload Plugin** in WordPress administration, select the ZIP and activate TradeMatrix after WooCommerce. The plugin initializes its site-prefixed schema and managed capabilities.
4. Open **TradeMatrix → Settings**. Confirm the store binding matches WooCommerce and pricing remains disabled. Open **Pricing rules** and **Pricing simulator** to check that the authorized workspace loads. On a published synthetic product, verify that WooCommerce still displays its native price.
5. If a dependency or activation check fails, read the WordPress or TradeMatrix notice and verify the actual PHP, WooCommerce and database versions. Keep the earlier artifact and diagnostic evidence. Rehearse uninstall only on an isolated synthetic installation. Deactivation and uninstall retain TradeMatrix data and settings.

The candidate includes built assets and the production Composer autoloader. The installation requires neither a frontend build nor Composer on the WordPress server.

This build produces an internal evaluation archive. TradeMatrix source is licensed under GPL-2.0-or-later. The archive carries the project LICENSE and preserves the distinct Composer loader notice at `vendor/composer/LICENSE`. License permissions and product release qualification are separate. The plugin uses the `tradematrix` text domain.
