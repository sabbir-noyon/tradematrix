<?php
/**
 * Plugin Name: TradeMatrix
 * Description: Manage wholesale pricing rules and customer groups for WooCommerce.
 * Version: 0.1.0
 * Author: Sabbir Noyon
 * Author URI: https://www.sabbirnoyon.com
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Requires at least: 7.0
 * Requires PHP: 8.3
 * Requires Plugins: woocommerce
 * Text Domain: tradematrix
 */

defined( 'ABSPATH' ) || exit;

$tradematrix_autoload = __DIR__ . '/vendor/autoload.php';
if ( PHP_VERSION_ID < 80300 || PHP_VERSION_ID >= 90000 || PHP_INT_SIZE !== 8 || ! is_readable( $tradematrix_autoload ) ) {
	$tradematrix_notice = static function () {
		return __( 'TradeMatrix requires 64-bit PHP 8.3 or newer and its generated Composer autoloader.', 'tradematrix' );
	};
	add_action(
		'admin_notices',
		static function () use ( $tradematrix_notice ) {
			if ( current_user_can( 'activate_plugins' ) ) {
				echo '<div class="notice notice-error"><p>' . esc_html( $tradematrix_notice() ) . '</p></div>';
			}
		}
	);
	register_activation_hook(
		__FILE__,
		static function () use ( $tradematrix_notice ) {
			wp_die( esc_html( $tradematrix_notice() ) );
		}
	);
	return;
}

require $tradematrix_autoload;
\SabbirTechLabs\TradeMatrix\Plugin::register( __FILE__ );
