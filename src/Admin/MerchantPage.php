<?php
/**
 * Hosts the merchant workspace in the WordPress administration area.
 *
 * @package TradeMatrix
 */

declare(strict_types=1);

namespace SabbirTechLabs\TradeMatrix\Admin;

use SabbirTechLabs\TradeMatrix\Application\Security\Authorization;
use SabbirTechLabs\TradeMatrix\Infrastructure\Rules\WooBinding;

final class MerchantPage {
	private const SLUG = 'tradematrix';
	private const HANDLE = 'tradematrix-merchant';
	private const SCRIPT = 'build/admin.js';
	private const STYLES = 'build/admin.css';

	private string $hook = '';

	public function __construct( private readonly string $pluginFile ) {}

	public function register(): void {
		add_action( 'admin_menu', $this->addMenu(...) );
		add_action( 'admin_enqueue_scripts', $this->enqueue(...) );
	}

	public function addMenu(): void {
		if ( ! in_array( true, self::access(), true ) ) {
			return;
		}

		$this->hook = add_menu_page(
			__( 'TradeMatrix', 'tradematrix' ),
			__( 'TradeMatrix', 'tradematrix' ),
			'manage_woocommerce',
			self::SLUG,
			$this->render(...),
			'dashicons-chart-bar'
		);
	}

	public function render(): void {
		if ( ! in_array( true, self::access(), true ) ) {
			wp_die( esc_html__( 'You cannot access the TradeMatrix merchant workspace.', 'tradematrix' ), '', array( 'response' => 403 ) );
			return;
		}

		echo '<div id="tradematrix-admin" class="wrap">';
		echo '<h1>' . esc_html__( 'TradeMatrix', 'tradematrix' ) . '</h1>';
		if ( $this->assetsAvailable() ) {
			echo '<p>' . esc_html__( 'Loading the merchant workspace…', 'tradematrix' ) . '</p>';
			echo '<noscript><p>' . esc_html__( 'Enable JavaScript to manage TradeMatrix.', 'tradematrix' ) . '</p></noscript>';
		} else {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'The TradeMatrix administration assets are unavailable. Install a complete plugin build.', 'tradematrix' ) . '</p></div>';
		}
		echo '</div>';
	}

	public function enqueue( string $hook ): void {
		if ( '' === $this->hook || $hook !== $this->hook ) {
			return;
		}

		$access = self::access();
		if ( ! in_array( true, $access, true ) || ! $this->assetsAvailable() ) {
			return;
		}

		$bootstrap = wp_json_encode(
			array(
				'access'  => $access,
				'binding' => WooBinding::current(),
				'links'   => self::nativeLinks( $access ),
				'lookup'  => array(
					'products'   => $access['rules'] && current_user_can( 'read_private_products' ),
					'categories' => $access['rules'] && current_user_can( 'manage_product_terms' ),
					'users'      => $access['groups'] && current_user_can( 'list_users' ),
				),
			),
			JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
		);
		if ( false === $bootstrap ) {
			return;
		}

		wp_enqueue_style( self::HANDLE, plugins_url( self::STYLES, $this->pluginFile ), array(), $this->version( self::STYLES ) );
		wp_enqueue_script(
			self::HANDLE,
			plugins_url( self::SCRIPT, $this->pluginFile ),
			array( 'wp-element', 'wp-api-fetch', 'wp-i18n' ),
			$this->version( self::SCRIPT ),
			true
		);
		wp_set_script_translations( self::HANDLE, 'tradematrix' );
		wp_add_inline_script( self::HANDLE, 'window.TradeMatrixAdmin = ' . $bootstrap . ';', 'before' );
	}

	private static function access(): array {
		$actor = get_current_user_id();

		return array(
			'rules'    => Authorization::rules( $actor ),
			'groups'   => Authorization::groups( $actor ),
			'settings' => Authorization::settings( $actor ),
		);
	}

	private static function nativeLinks( array $access ): object {
		$links = array();
		if ( $access['rules'] && current_user_can( 'edit_products' ) ) {
			$links['products'] = admin_url( 'edit.php?post_type=product' );
		}
		if ( $access['rules'] && current_user_can( 'manage_product_terms' ) ) {
			$links['categories'] = admin_url( 'edit-tags.php?taxonomy=product_cat&post_type=product' );
		}
		if ( $access['groups'] && current_user_can( 'list_users' ) ) {
			$links['users'] = admin_url( 'users.php' );
		}

		return (object) $links;
	}

	private function assetsAvailable(): bool {
		$root = dirname( $this->pluginFile ) . '/';

		return is_readable( $root . self::SCRIPT ) && is_readable( $root . self::STYLES );
	}

	private function version( string $asset ): string|false {
		$modified = filemtime( dirname( $this->pluginFile ) . '/' . $asset );

		return false === $modified ? false : (string) $modified;
	}
}
