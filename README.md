# TradeMatrix

TradeMatrix is a WooCommerce plugin for managing wholesale rules and customer groups. It provides restricted REST endpoints, exact decimal rule storage, and recoverable database operations. The pricing engine starts disabled. An explicit loopback-only development preview exercises wholesale cart pricing and restricts checkout for affected carts.

## Local development

Use a disposable single-site WordPress installation with WooCommerce 11.3.1 or later, PHP 8.3 or later on a 64-bit runtime with mysqli/mysqlnd, and a writable MariaDB 10.11 or later primary using InnoDB. The database adapter checks that it can open a separate session against the WordPress database. Database drop-ins and clustered routing require separate verification.

Run the following from the plugin source directory to generate its Composer autoloader and install the locked development tools:

```sh
composer install --no-plugins --no-scripts
composer install --working-dir=tools/php-compatibility --no-plugins --no-scripts
php vendor/bin/phpunit
```

Use `composer install --no-dev --no-plugins --no-scripts` in a separate plugin build to generate the runtime autoloader without development dependencies. Install and activate TradeMatrix after WooCommerce. Activation verifies and initializes its site-prefixed tables and managed roles. Deactivation and uninstall retain merchant data. See [the internal package guide](docs/package.md) for a reproducible local ZIP and installation checks.

See [the storage schema](docs/schema.md), [the administration API](docs/foundation-api.md), and [the WooCommerce cart contract](docs/woocommerce-contract.md) for the implemented boundaries. Keep local database configuration, backup files, and browser artifacts out of this checkout.
