<?php
/**
 * Read-only dependency and retention checks on a local WordPress installation.
 *
 * @package TradeMatrix
 */

require_once __DIR__ . '/Support.php';

use SabbirTechLabs\TradeMatrix\Application\Security\Roles;
use SabbirTechLabs\TradeMatrix\Infrastructure\Database\Connection;
use SabbirTechLabs\TradeMatrix\Infrastructure\Database\Tables;
use SabbirTechLabs\TradeMatrix\Runtime;
use function SabbirTechLabs\TradeMatrix\Tests\Integration\actor;
use function SabbirTechLabs\TradeMatrix\Tests\Integration\check;
use function SabbirTechLabs\TradeMatrix\Tests\Integration\nativePrices;
use function SabbirTechLabs\TradeMatrix\Tests\Integration\request;
use function SabbirTechLabs\TradeMatrix\Tests\Integration\requireLocalSite;
use function SabbirTechLabs\TradeMatrix\Tests\Integration\requireTestSite;
use function SabbirTechLabs\TradeMatrix\Tests\Integration\writeEvidence;

requireLocalSite();
$action    = $args[0] ?? '';
$directory = $args[1] ?? '';
$admin     = actor( 'lane_admin', 'administrator' );

if ( 'woocommerce-skipped' === $action ) {
	check( ! defined( 'WC_VERSION' ) && class_exists( Runtime::class ), 'Start WP-CLI with WooCommerce skipped and TradeMatrix active.' );
	$problem = Runtime::problem();
	check( is_string( $problem ) && str_contains( $problem, 'WooCommerce' ), 'Missing WooCommerce did not trigger a dependency error.' );
	wp_set_current_user( $admin->ID );
	ob_start();
	try {
		do_action( 'admin_notices' );
		$notice = ob_get_contents();
	} finally {
		ob_end_clean();
	}
	check( str_contains( $notice, esc_html( $problem ) ), 'TradeMatrix did not register the dependency notice.' );
	request( $admin->ID, 'GET', '/rules', 404 );
	request( $admin->ID, 'GET', '/settings', 404 );
	writeEvidence( $directory, 'woocommerce-skipped.json', [ 'wordpress_booted' => true, 'dependency_notice' => true, 'rules_and_settings_status' => 404 ] );
	echo "TradeMatrix booted with WooCommerce skipped, displayed its dependency notice and withheld REST routes.\n";
	return;
}

check( 'retention' === $action, 'Specify a supported lifecycle action.' );
requireTestSite();
check( Runtime::problem() === null && Runtime::problem( true ) !== null, 'Single-site runtime or network activation guard differs from the expected configuration.' );
$roles = new Roles();
$roles->assertInstallable();
$managed = [];
foreach ( [ Roles::STANDARD, Roles::VIP ] as $name ) {
	$managed[ $name ] = get_role( $name )->capabilities;
}
check( $managed === [ Roles::STANDARD => [], Roles::VIP => [] ], 'Managed roles hold unexpected capabilities.' );
$owner = get_option( 'tmx_managed_roles_v1' );
// Simulate pre-existing managed names without ownership in this process only.
add_filter( 'option_tmx_managed_roles_v1', '__return_false' );
try {
	try {
		$roles->assertInstallable();
		throw new LogicException( 'Unowned role names were accepted.' );
	} catch ( RuntimeException $error ) {
		check( str_contains( $error->getMessage(), 'role name is already in use' ), 'Unexpected role collision result.' );
	}
} finally {
	remove_filter( 'option_tmx_managed_roles_v1', '__return_false' );
}
check( get_option( 'tmx_managed_roles_v1' ) === $owner, 'Role ownership changed during the process-only collision check.' );

require_once ABSPATH . 'wp-admin/includes/plugin.php';
$file = 'tradematrix/tradematrix.php';
check( is_uninstallable_plugin( $file ) && ! isset( ( (array) get_option( 'uninstall_plugins' ) )[ $file ] ), 'Expected a file-only uninstall entry point.' );
check( ! has_action( 'pre_uninstall_plugin' ), 'Another callback could interfere with the isolated uninstall retention check.' );
$snapshot = static function (): array {
	$db = Connection::open();
	try {
		return $db->transaction(
			static function () use ( $db ): array {
				$hashes = [];
				$tables = Tables::forSite();
				foreach ( Tables::KEYS as $key ) {
					$name = $tables->name( $key );
					$rows = $db->rows( "SELECT * FROM {$name}" );
					$records = array_map( 'serialize', $rows );
					sort( $records, SORT_STRING );
					$hashes[ $key ] = hash( 'sha256', serialize( $records ) );
				}
				return $hashes;
			},
			true
		);
	} finally {
		$db->close();
	}
};
$before = $snapshot();
$prices = nativePrices();
$roleSnapshot = wp_roles()->roles;
$active = get_option( 'active_plugins' );
// Invoke core's uninstall dispatch. The dispatch itself does not delete plugin files.
check( uninstall_plugin( $file ) === true, 'WordPress did not execute the TradeMatrix uninstall file.' );
check( $snapshot() === $before && wp_roles()->roles === $roleSnapshot && get_option( 'active_plugins' ) === $active && nativePrices() === $prices, 'Uninstall retention changed database rows, roles, activation or native prices.' );
writeEvidence( $directory, 'lifecycle-retention.json', [ 'network_activation_denied' => true, 'role_collision_rejected' => true, 'uninstall_dispatch_retained_tables' => count( $before ), 'roles_retained' => true ] );
echo "Network activation guard, role collision rejection and default uninstall retention verified.\n";
