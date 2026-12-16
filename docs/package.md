# Building and verifying an internal candidate

Use a clean Git checkout, 64-bit PHP 8.3 or later with mysqli and zip, and a verified local Composer PHAR. Rebuild and verify the committed merchant assets before packaging. Use a new output folder outside the checkout with an existing parent.

```sh
php tools/build-package.php --composer=/path/to/composer.phar --output=/path/to/new-output
```

The builder stages the selected file bytes from the committed Git tree. Its allowlist covers the plugin entry point, uninstall handler, PHP sources, required styles and scripts, committed merchant assets, Composer configuration and product documentation. It generates the runtime autoloader offline with Composer scripts and plugins disabled. Composer's runtime license notice travels with its generated files. The build checks the exact Composer file set and screens packaged content for private fixture markers and common credential formats without printing matching values. Runtime dependencies added to the lockfile require a packaging and license update.

The ZIP has a single `tradematrix/` folder. Stable entry order, stored bytes, permissions and timestamps make repeated builds reproducible with the same committed inputs, PHP ZIP implementation and verified Composer PHAR. The separate `manifest.json` records source commit, plugin version, Composer provenance, archive SHA-256 and the size and SHA-256 of every entry. Compare two builds and verify each extracted file against its manifest. Preserve a failed build directory for diagnosis and use a fresh output folder for the next attempt.

## Installation check

Verify the archive hash first. Use a dedicated disposable single-site WordPress installation with a supported 64-bit PHP runtime, WooCommerce and MariaDB/InnoDB. In WordPress admin, choose **Plugins → Add Plugin → Upload Plugin**, then select the ZIP. Activate WooCommerce and TradeMatrix. Verify that the plugin opens its merchant workspace, creates the expected site-prefixed schema and retains the default-disabled pricing configuration. Leave the engine disabled for package qualification. Confirm uninstall retention only on a dedicated disposable synthetic fixture.

This archive is an internal, non-production candidate. Public distribution requires product licensing and author approval, compatibility qualification and release review. The plugin uses the `tradematrix` text domain and preserves the copy of Composer's license distributed with its loader.
