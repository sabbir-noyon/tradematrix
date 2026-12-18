# TradeMatrix

**WooCommerce B2B Pricing & Wholesale Engine**

TradeMatrix gives wholesale merchants one place to configure pricing rules, manage buyer eligibility, and explain how a price was calculated. It uses WooCommerce product data and preserves native catalog prices. A read-only simulator lets merchants inspect a decision before changing a rule.

**Stack:** PHP · WordPress · WooCommerce · React · TypeScript · MariaDB

## What merchants can do

| Workflow | Capability |
| --- | --- |
| **Configure pricing** | Create flat or quantity-tiered rules for products, variations, categories, or the eligible catalog. Use a percentage discount, a fixed discount, or a fixed unit price. |
| **Manage eligibility** | Assign eligible buyers to Standard or VIP and compare their pricing decisions with the retail context. |
| **Inspect a decision** | Use the read-only simulator with catalog data or a hypothetical base price. See the winning rule, selected tier, or reason for fallback. |
| **Review store currency** | Acknowledge currency and precision changes before editing fixed amounts. Version checks, rule revisions, and operation receipts support safe edits and retries. |

The evaluator uses exact minor units. One rule wins based on deterministic precedence. The highest eligible quantity threshold sets the price for all eligible units of the selected purchasable item. Discounts do not stack. See the [pricing contract](docs/pricing-engine.md) and [merchant workspace guide](docs/merchant-workspace.md).

## Architecture

```mermaid
flowchart LR
    UI["WordPress merchant workspace<br/>React and TypeScript"] --> REST["Permission-checked REST routes"]
    REST --> APP["PHP application services"]
    APP --> DB["MariaDB rules and settings"]
    APP --> ENGINE["Exact-money pricing evaluator"]
    WC["WooCommerce product context"] --> APP
    WC --> CATALOG["Catalog estimate adapter"]
    CATALOG --> ENGINE
```

The merchant workspace uses WordPress authentication and capability checks for administrative data and writes. The pricing evaluator is independent of WordPress. WooCommerce adapters provide product context and keep eligible estimates separate from native catalog prices. See the [REST contract](docs/foundation-api.md), [schema](docs/schema.md) and [WooCommerce contract](docs/woocommerce-contract.md).

## Demonstration and operating scope

The demonstration covers merchant rule administration, customer groups, simulation, and native price fallback with wholesale pricing and purchasing disabled. Separate synthetic examples illustrate quantity tiers, variation estimates, and cart price-review messages. They do not place orders.

Source evaluation is intended for isolated test sites. Live wholesale checkout and payments, shared-cache isolation, and integrated order audit remain outside the qualified operating scope. Catalog estimates have explicit context and theme boundaries. See [catalog estimates](docs/catalog-estimates.md) and [historical order audit](docs/historical-order-audit.md).

## Install in a test site

Use a dedicated single-site WordPress environment with WooCommerce active, 64-bit PHP with mysqli/mysqlnd, and a writable MariaDB 10.11 or later InnoDB primary. TradeMatrix’s database adapter verifies an independent session to that primary. Database proxies, drop-ins, and other hosting arrangements require separate qualification.

| Previously tested lane | WordPress | WooCommerce | PHP | MariaDB |
| --- | --- | --- | --- | --- |
| Minimum | 7.0.9 | 11.3.1 | 8.3.37 | 10.11.20 |
| Current | 7.1.5 | 11.3.1 | 8.5.13 | 11.8.10 |

Verify the archive checksum before uploading through **Plugins → Add Plugin → Upload Plugin**. Activate TradeMatrix after WooCommerce, then confirm the store binding and disabled pricing in **TradeMatrix → Settings**. Deactivation and uninstall retain merchant data. See the [package and installation guide](docs/package.md) to build and check an archive.

## Develop and verify

```sh
composer install --no-plugins --no-scripts
composer install --working-dir=tools/php-compatibility --no-plugins --no-scripts
php vendor/bin/phpunit
npm ci
npm run check:types
npm test
node --test tests/Unit/catalog-estimate.test.js
npm run build
```

Previously verified with PHPUnit 12.5.45: **151 tests and 1,150 assertions per PHP lane** on PHP 8.3.37 and 8.5.13. These are the recorded unit suite results. The repository’s PHP workflow runs syntax, unit, WordPress coding standards, and PHP compatibility checks. Frontend checks cover TypeScript, admin transport, catalog estimate interactions, and the production build.

| Path | Contents |
| --- | --- |
| [src/Domain](src/Domain) | Pricing and money rules |
| [src/Application](src/Application) | Rule, settings, group, and simulation workflows |
| [src/Infrastructure](src/Infrastructure) | WordPress, WooCommerce, and persistence adapters |
| [ui](ui), [assets](assets), [build](build) | Admin source, storefront assets, and generated admin assets |
| [tests/Unit](tests/Unit) | PHP unit tests and JavaScript checks |
| [docs](docs), [tools/build-package.php](tools/build-package.php) | Technical contracts and the reproducible package builder |

## License

TradeMatrix source is licensed under the **GNU General Public License, version 2 or, at your option, any later version** (`GPL-2.0-or-later`). See [LICENSE](LICENSE) for the complete GNU GPL version 2 text. Third-party files retain their respective licenses. Built archives include the Composer autoloader’s license notice.

## Author

**Author: Sabbir Noyon**

**Website:** [https://www.sabbirnoyon.com](https://www.sabbirnoyon.com)
