<?php
/**
 * Shared read-only storefront estimate presentation.
 *
 * @package TradeMatrix
 */

declare(strict_types=1);

namespace SabbirTechLabs\TradeMatrix\Infrastructure\WooCommerce;

final class CatalogEstimateView {
	private const HANDLE = 'tradematrix-catalog-estimate';

	public static function enqueue(): void {
		$plugin = dirname( __DIR__, 3 ) . '/tradematrix.php';
		wp_enqueue_style( self::HANDLE, plugins_url( 'assets/css/catalog-estimate.css', $plugin ), [], '4' );
		wp_enqueue_script( self::HANDLE, plugins_url( 'assets/js/catalog-estimate.js', $plugin ), [ 'jquery' ], '4', true );
	}

	public static function archive( string $label ): void {
		printf(
			'<p class="tmx-estimate-card" hidden data-tmx-private-catalog data-tmx-catalog-archive><span>%1$s</span> <strong>%2$s</strong></p>',
			esc_html__( 'Estimated wholesale unit price', 'tradematrix' ),
			esc_html( $label )
		);
	}

	public static function product( string $schedule, int $productId ): void {
		?>
		<section class="tmx-estimate" hidden data-tmx-private-catalog data-tmx-catalog="<?php echo esc_attr( $schedule ); ?>"
			data-product="<?php echo esc_attr( (string) $productId ); ?>"
			data-fallback="<?php esc_attr_e( 'Wholesale estimates are unavailable for this selection.', 'tradematrix' ); ?>"
			data-selection="<?php esc_attr_e( 'Choose a variation to see an estimate.', 'tradematrix' ); ?>"
			data-checking="<?php esc_attr_e( 'Checking the selected variation…', 'tradematrix' ); ?>"
			data-quantity="<?php esc_attr_e( 'Use a supported whole quantity to see an estimate.', 'tradematrix' ); ?>"
			data-native="<?php esc_attr_e( 'Native price applies', 'tradematrix' ); ?>"
			data-current="<?php esc_attr_e( 'Your quantity', 'tradematrix' ); ?>"
			aria-label="<?php esc_attr_e( 'Wholesale pricing estimate', 'tradematrix' ); ?>">
			<div class="tmx-estimate__summary">
				<div>
					<h2><?php esc_html_e( 'Estimated wholesale unit price', 'tradematrix' ); ?></h2>
					<output data-tmx-catalog-price aria-live="polite" aria-atomic="true"></output>
				</div>
				<p><?php esc_html_e( 'Estimates are per unit for the selected item and quantity. Check the current WooCommerce price in your cart.', 'tradematrix' ); ?></p>
			</div>
			<table class="tmx-estimate__tiers" hidden>
				<caption><?php esc_html_e( 'Quantity pricing', 'tradematrix' ); ?></caption>
				<thead><tr><th scope="col"><?php esc_html_e( 'Units', 'tradematrix' ); ?></th><th scope="col"><?php esc_html_e( 'Estimate per unit', 'tradematrix' ); ?></th></tr></thead>
				<tbody data-tmx-catalog-tiers></tbody>
			</table>
		</section>
		<?php
	}
}
