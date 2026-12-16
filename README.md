# TradeMatrix

TradeMatrix is a WordPress plugin for managing wholesale pricing rules and customer groups in WooCommerce. The merchant workspace brings rules, customer assignments, a read-only pricing simulator and store currency settings into one interface.

## What merchants can do

- Define flat or quantity-tiered rules for products, variations, categories or the eligible catalog. Apply percentage discounts, fixed discounts or fixed unit prices.
- Assign eligible customers to Standard or VIP and compare their pricing decisions with retail. The simulator explains the winning rule using catalog data or a hypothetical base price.
- Review currency and precision changes before editing fixed amounts. Rules, revisions and operation receipts are persisted by the server.
- Retain native WooCommerce catalog prices. Eligible storefront estimates are a separate presentation surface in explicitly supported environments.

The evaluator uses exact minor units and deterministic precedence. One rule wins for the selected purchasable item, and the highest eligible threshold sets the price for all its eligible units. Discounts do not stack. See the [pricing contract](docs/pricing-engine.md) and [merchant guide](docs/merchant-workspace.md).

## Install an internal candidate

Use a dedicated single-site WordPress environment with WooCommerce active. Tested combinations use WordPress 7.0.9 or 7.1.5, WooCommerce 11.3.1, 64-bit PHP 8.3.37 or 8.5.13 with mysqli/mysqlnd, and a writable MariaDB 10.11.20 or 11.8.10 InnoDB primary. The database adapter verifies an independent session to the same writable primary. Database proxies, drop-ins and other hosting environments require separate qualification.

Verify the ZIP checksum, then select **Plugins → Add Plugin → Upload Plugin** in WordPress administration. Activate TradeMatrix and open **TradeMatrix → Settings** to verify the binding and disabled pricing state. See the [package and installation guide](docs/package.md).

TradeMatrix ships with wholesale pricing disabled. This candidate supports evaluated merchant administration and native-price fallback in the tested environments. Live wholesale checkout, payment, shared-cache isolation and integrated order audit are separate release qualifications. Public distribution is pending product licensing and release approval.

## Build and test from source

Run the locked PHP and frontend toolchains in a source checkout.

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

Use the production build process in the [package guide](docs/package.md) to generate a reproducible archive with runtime Composer files and versioned assets. Deactivation and uninstall retain merchant data. See the [REST contract](docs/foundation-api.md), [schema](docs/schema.md), [catalog estimates](docs/catalog-estimates.md) and [WooCommerce contract](docs/woocommerce-contract.md) for operational boundaries.
