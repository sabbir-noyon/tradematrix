<?php
/**
 * Private estimates for supported classic storefront templates.
 *
 * @package TradeMatrix
 */

declare(strict_types=1);

namespace SabbirTechLabs\TradeMatrix\Infrastructure\WooCommerce;

use DateTimeImmutable;
use SabbirTechLabs\TradeMatrix\Application\Cart\Shopper;
use SabbirTechLabs\TradeMatrix\Application\Catalog\CatalogTiers;
use SabbirTechLabs\TradeMatrix\Application\Rules\RuleService;
use SabbirTechLabs\TradeMatrix\Application\Security\Authorization;
use SabbirTechLabs\TradeMatrix\Domain\Pricing\Money;
use SabbirTechLabs\TradeMatrix\Domain\Pricing\PricingContext;
use SabbirTechLabs\TradeMatrix\Domain\Pricing\PricingSnapshot;
use SabbirTechLabs\TradeMatrix\Domain\Pricing\RuleEvaluator;
use Throwable;
use WC_Product;
use WC_Product_Variable;
use WC_Session_Handler;

final class CatalogPreview {
	private const PRODUCT_LIMIT = 12;
	private const VARIATION_LIMIT = 12;

	private bool $privateResponse = false;
	private ?PricingSnapshot $snapshot = null;
	private int $archiveEstimates = 0;
	private bool $singleRendered = false;

	public function register(): void {
		if ( ! defined( 'TRADEMATRIX_LOCAL_CATALOG_PREVIEW' ) || true !== TRADEMATRIX_LOCAL_CATALOG_PREVIEW
			|| 'local' !== wp_get_environment_type()
			|| ! in_array( wp_parse_url( home_url(), PHP_URL_HOST ), [ '127.0.0.1', '[::1]', '::1' ], true ) ) {
			return;
		}

		add_action( 'template_redirect', $this->admitPrivateResponse(...), 0 );
		add_action( 'woocommerce_after_shop_loop_item_title', $this->archive(...), 11 );
		add_action( 'woocommerce_single_product_summary', $this->single(...), 11 );
		add_action( 'wp_enqueue_scripts', $this->enqueue(...), 20 );
	}

	public function admitPrivateResponse(): void {
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Strictly compare the server method with the only admitted method.
		if ( 'GET' !== wp_unslash( $_SERVER['REQUEST_METHOD'] ?? '' ) || ! is_user_logged_in() || headers_sent() || is_feed() || is_embed()
			|| wp_doing_ajax() || wp_is_serving_rest_request() || wp_is_block_theme()
			|| ( defined( 'WP_CACHE' ) && WP_CACHE ) || wp_using_ext_object_cache()
			|| ( defined( 'DONOTCACHEPAGE' ) && true !== DONOTCACHEPAGE )
			|| ! ( is_product() || is_shop() || is_product_taxonomy() ) ) {
			return;
		}

		nocache_headers();
		$this->privateResponse = self::hasPrivateCacheControl();
	}

	private static function hasPrivateCacheControl(): bool {
		$headers = array_values( array_filter(
			headers_list(),
			static fn ( string $value ): bool => str_starts_with( strtolower( $value ), 'cache-control:' )
		) );
		if ( 1 !== count( $headers ) ) {
			return false;
		}
		$directives = array_map( 'trim', explode( ',', strtolower( substr( $headers[0], strlen( 'cache-control:' ) ) ) ) );
		return in_array( 'private', $directives, true ) && in_array( 'no-store', $directives, true )
			&& [] === array_diff( $directives, [ 'private', 'no-store', 'no-cache', 'must-revalidate', 'max-age=0' ] );
	}

	public function enqueue(): void {
		if ( $this->privateResponse ) {
			wp_enqueue_script(
				'tradematrix-catalog-estimate',
				plugins_url( 'assets/js/catalog-estimate.js', dirname( __DIR__, 3 ) . '/tradematrix.php' ),
				[ 'jquery' ],
				'2',
				true
			);
		}
	}

	public function archive(): void {
		global $product;
		if ( ! $this->privateResponse || ! ( is_shop() || is_product_taxonomy() ) || ! $product instanceof WC_Product
			|| wc_get_loop_prop( 'is_shortcode' ) || ! $product->is_type( 'simple' ) || $this->archiveEstimates >= self::PRODUCT_LIMIT ) {
			return;
		}

		++$this->archiveEstimates;
		$options = $this->estimate( $product, false );
		$price   = $options[ $product->get_id() ][0]['label'] ?? null;
		if ( null !== $price && self::hasPrivateCacheControl() ) {
			printf( '<p class="tmx-catalog-estimate" data-tmx-private-catalog>%1$s %2$s</p>', esc_html__( 'Wholesale estimate per unit', 'tradematrix' ), esc_html( $price ) );
		}
	}

	public function single(): void {
		global $product;
		if ( ! $this->privateResponse || ! is_product() || ! $product instanceof WC_Product || $this->singleRendered || get_queried_object_id() !== $product->get_id() ) {
			return;
		}
		$options = $this->estimate( $product, true );
		$encoded = wp_json_encode( $options );
		if ( [] === $options || ! is_string( $encoded ) || ! self::hasPrivateCacheControl() ) {
			return;
		}
		$this->singleRendered = true;
		$initial = $options[ $product->get_id() ][0]['label'] ?? '';
		printf(
			'<section hidden data-tmx-private-catalog data-tmx-catalog="%1$s" data-product="%2$s" data-fallback="%6$s"><p><span>%3$s</span> <output data-tmx-catalog-price aria-live="polite">%4$s</output></p><p>%5$s</p><ul data-tmx-catalog-tiers></ul></section>',
			esc_attr( $encoded ),
			esc_attr( (string) $product->get_id() ),
			esc_html__( 'Wholesale estimate per unit', 'tradematrix' ),
			esc_html( $initial ?: __( 'Choose an eligible item and quantity.', 'tradematrix' ) ),
			esc_html__( 'Cart pricing is calculated separately.', 'tradematrix' ),
			esc_attr__( 'No estimate for this selection.', 'tradematrix' )
		);
	}

	private function estimate( WC_Product $product, bool $full ): array {
		try {
			$authority = new Shopper();
			$shopper   = $authority->read( self::ownsSession() );
			$binding   = $shopper['binding'] ?? null;
			if ( ! in_array( $shopper['group'], [ 'standard', 'vip' ], true ) || null === $binding || post_password_required( $product->get_id() ) ) {
				return [];
			}

			$this->snapshot ??= PricingSnapshot::fromStorage( ( new RuleService( Authorization::rules(...) ) )->snapshot() );
			$snapshot = $this->snapshot;
			if ( 'available' !== $snapshot->state || ! $snapshot->enabled || $snapshot->reviewRequired
				|| $snapshot->epoch !== $shopper['epoch'] || $snapshot->revision !== $shopper['revision'] ) {
				return [];
			}

			$leaves = [ null ];
			if ( $product instanceof WC_Product_Variable && $product->is_type( 'variable' ) ) {
				$children = $product->get_children();
				$leaves   = $product->get_visible_children();
				if ( ! $full || ! self::boundedIds( $children ) || ! self::boundedIds( $leaves )
					|| [] !== array_diff( $leaves, $children ) ) {
					return [];
				}
			}
			$taxBasis = self::taxBasis();
			if ( $taxBasis[0] && ! in_array( $taxBasis[2], [ 'incl', 'excl' ], true ) ) {
				return [];
			}
			$clock   = new DateTimeImmutable();
			$catalog = new CanonicalCatalog();
			$options = [];
			foreach ( $leaves as $variation ) {
				$item = $catalog->read( (string) $product->get_id(), null === $variation ? null : (string) $variation, $binding['decimals'] );
				if ( ! $item->supported || ! $item->product->is_purchasable() || ! $item->product->is_in_stock()
					|| ( null !== $variation && ! $item->product->variation_is_active() )
					|| ! self::hasCurrentSalePrice( $item, $binding['decimals'] ) ) {
					continue;
				}
				$context = new PricingContext(
					$binding['currency'], $binding['decimals'], $shopper['group'], (string) $product->get_id(),
					null === $variation ? null : (string) $variation, $item->categoryIds, $item->basePrice, 1, true, $clock
				);
				$rows = $full && ! $item->product->is_sold_individually() ? ( new CatalogTiers() )->estimate( $context, $snapshot ) : self::unit( $context, $snapshot );
				if ( [] !== $rows ) {
					$options[ $item->product->get_id() ] = array_map(
						static fn ( array $row ): array => [
							'minimum' => $row['minimum'],
							'label'   => null === $row['amount'] ? null : self::format( $item->product, $row['amount'], $binding ),
						],
						$rows
					);
				}
			}

			return $taxBasis === self::taxBasis() && $shopper === $authority->read( self::ownsSession() ) ? $options : [];
		} catch ( Throwable $error ) {
			return [];
		}
	}

	private static function hasCurrentSalePrice( CanonicalItem $item, int $scale ): bool {
		$product = $item->product;
		if ( ! $product->get_date_on_sale_from( 'edit' ) && ! $product->get_date_on_sale_to( 'edit' ) ) {
			return true;
		}

		// WooCommerce can evaluate sale dates before its scheduled job updates the active price.
		$expected = $product->is_on_sale( 'edit' ) ? $product->get_sale_price( 'edit' ) : $product->get_regular_price( 'edit' );
		if ( null === $item->basePrice || ! is_string( $expected ) ) {
			return false;
		}
		try {
			return Money::parse( $item->basePrice, $scale, true ) === Money::parse( $expected, $scale, true );
		} catch ( \InvalidArgumentException $error ) {
			return false;
		}
	}
	private static function boundedIds( mixed $ids ): bool {
		if ( ! is_array( $ids ) || count( $ids ) > self::VARIATION_LIMIT ) {
			return false;
		}
		$seen = [];
		foreach ( $ids as $id ) {
			if ( ! is_int( $id ) || $id < 1 || isset( $seen[ $id ] ) ) {
				return false;
			}
			$seen[ $id ] = true;
		}
		return true;
	}

	private static function taxBasis(): array {
		return [ wc_tax_enabled(), wc_prices_include_tax(), get_option( 'woocommerce_tax_display_shop' ) ];
	}

	private static function ownsSession(): bool {
		$session = WC()->session;
		return $session instanceof WC_Session_Handler && get_current_user_id() > 0
			&& (string) $session->get_customer_id() === (string) get_current_user_id();
	}

	private static function unit( PricingContext $context, PricingSnapshot $snapshot ): array {
		$decision = ( new RuleEvaluator() )->evaluate( $context, $snapshot );
		return 'applied' === $decision->outcome ? [ [ 'minimum' => 1, 'amount' => Money::format( $decision->effectiveMinor, $context->decimals ) ] ] : [];
	}

	private static function format( WC_Product $product, string $amount, array $binding ): string {
		$display = wc_get_price_to_display( $product, [ 'price' => $amount, 'qty' => 1, 'display_context' => 'shop' ] );
		if ( ( ! is_float( $display ) && ! is_int( $display ) ) || ! is_finite( (float) $display ) || $display < 0 ) {
			throw new \UnexpectedValueException( 'Invalid native catalog display amount.' );
		}
		return html_entity_decode(
			wp_strip_all_tags( wc_price( $display, [ 'currency' => $binding['currency'], 'decimals' => $binding['decimals'] ] ) ),
			ENT_QUOTES | ENT_HTML5,
			'UTF-8'
		);
	}
}
