<?php
/**
 * Exercise receipt persistence in an explicitly opted-in, offline minimum clone.
 *
 * Bootstrap the clone's WordPress in CLI with TMX_CHECKOUT_RECEIPTS_OFFLINE_PROBE
 * defined as true, then require this file. No native payment or completion is run.
 *
 * @package TradeMatrix
 */

declare(strict_types=1);

use SabbirTechLabs\TradeMatrix\Application\Cart\Shopper;
use SabbirTechLabs\TradeMatrix\Application\Rules\SettingsService;
use SabbirTechLabs\TradeMatrix\Application\Security\Authorization;
use SabbirTechLabs\TradeMatrix\Application\Security\GroupService;
use SabbirTechLabs\TradeMatrix\Domain\Checkout\NativeAmount;
use SabbirTechLabs\TradeMatrix\Infrastructure\Checkout\QuoteStore;
use SabbirTechLabs\TradeMatrix\Infrastructure\Database\Connection;
use SabbirTechLabs\TradeMatrix\Infrastructure\Database\Schema;
use SabbirTechLabs\TradeMatrix\Infrastructure\Database\Tables;

if ( 'cli' !== PHP_SAPI || ! defined( 'TMX_CHECKOUT_RECEIPTS_OFFLINE_PROBE' ) || true !== TMX_CHECKOUT_RECEIPTS_OFFLINE_PROBE
	|| ! defined( 'DB_NAME' ) || ! defined( 'DB_USER' ) || ! defined( 'DB_HOST' )
	|| DB_USER !== DB_NAME || '127.0.0.1:13782' !== DB_HOST
	|| 1 !== preg_match( '/\Atmxv4receiptminimum[0-9a-f]{12}\z/', DB_NAME )
	|| 'local' !== wp_get_environment_type()
	|| ( defined( 'TMX_BROWSER_TEST_GATEWAY' ) && TMX_BROWSER_TEST_GATEWAY )
	|| class_exists( 'TradeMatrix_Phase3C_Probe_Gateway', false ) ) {
	throw new RuntimeException( 'Use an opted-in offline minimum receipt clone.' );
}

$check = static function ( bool $condition, string $failure ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $failure );
	}
};
$deny = static function ( callable $action, string $message ) use ( $check ): void {
	try {
		$action();
	} catch ( InvalidArgumentException | UnexpectedValueException $error ) {
		$check( $message === $error->getMessage(), 'Unexpected receipt denial.' );
		return;
	}
	throw new RuntimeException( 'A forbidden receipt operation succeeded.' );
};

$db = Connection::open();
try {
	$identity = $db->row( "SELECT DATABASE() AS schema_name, SUBSTRING_INDEX(CURRENT_USER(), '@', 1) AS scoped_user" );
	$check( DB_NAME === $identity['schema_name'] && DB_USER === $identity['scoped_user'], 'Receipt clone connection identity is unsafe.' );
	$tables = Tables::forSite();
	$schema = new Schema( $db, $tables );
	$schema->assertReady();
	$check( 4 === Schema::VERSION, 'Unexpected receipt schema version.' );
	$quotes = $tables->name( 'checkout_quote' );
	$owners = $tables->name( 'checkout_owner' );
	$runs = $tables->name( 'checkout_run' );
	$probeOwners = [ random_bytes( 32 ), random_bytes( 32 ) ];
	$prior = static function () use ( $db, $quotes, $owners, $runs, $probeOwners ): array {
		return [
			$db->rows( "SELECT * FROM {$owners} WHERE owner_digest NOT IN (?, ?) ORDER BY owner_digest", $probeOwners ),
			$db->rows( "SELECT * FROM {$quotes} WHERE owner_digest NOT IN (?, ?) ORDER BY quote_digest", $probeOwners ),
			$db->rows( "SELECT r.* FROM {$runs} r INNER JOIN {$quotes} q ON q.fence = r.fence WHERE q.owner_digest NOT IN (?, ?) ORDER BY r.run_id", $probeOwners ),
		];
	};
	$before = $prior();
	$heldDraftRegression = 'skipped_missing_baseline_draft';
	// Draft 22 is the original Store API held draft copied from the minimum browser fixture.
	$baselineDraftId = 22;
	$held = $db->row(
		"SELECT q.fence, q.state, o.active_fence FROM {$quotes} q
		INNER JOIN {$owners} o ON o.owner_digest = q.owner_digest WHERE q.order_id = ?",
		[ $baselineDraftId ]
	);
	if ( null !== $held ) {
		$check( 'order_bound' === $held['state'] && $held['fence'] === $held['active_fence'], 'Original held draft fence was not intact.' );
		$readDraft = static function () use ( $baselineDraftId ): array {
			$native = new WC_Order( $baselineDraftId );
			return [
				'status'      => $native->get_status( 'edit' ),
				'origin'      => $native->get_created_via( 'edit' ),
				'paid_date'   => $native->get_date_paid( 'edit' ),
				'transaction' => $native->get_transaction_id( 'edit' ),
				'marker'      => $native->get_meta( '_tmx_held_checkout_fence_v1', true, 'edit' ),
				'total'       => $native->get_total( 'edit' ),
				'currency'    => $native->get_currency( 'edit' ),
			];
		};
		$draft = $readDraft();
		$check( 'checkout-draft' === $draft['status'] && 'store-api' === $draft['origin']
			&& null === $draft['paid_date'] && '' === $draft['transaction']
			&& hash( 'sha256', $held['fence'] ) === $draft['marker'] && '0' === NativeAmount::minor( $draft['total'], 2 ),
			'Original order is outside the protected zero-payable draft scope.'
		);
		$check( has_action( 'woocommerce_pre_payment_complete' ) && has_action( 'woocommerce_before_order_object_save' ),
			'Protected draft hooks are unavailable.'
		);
		$sentinelHit = false;
		$sentinel = static function ( int $orderId ) use ( $baselineDraftId, &$sentinelHit ): void {
			if ( $baselineDraftId === $orderId ) {
				$sentinelHit = true;
				throw new Error( 'Offline safety sentinel stopped the protected draft operation.' );
			}
		};
		$saveSentinel = static function ( WC_Order $order ) use ( $sentinel ): void {
			$sentinel( $order->get_id() );
		};
		// A regression must halt before native writes even if the actual guard is missing.
		add_action( 'woocommerce_pre_payment_complete', $sentinel, PHP_INT_MIN + 1, 1 );
		add_action( 'woocommerce_before_order_object_save', $saveSentinel, PHP_INT_MAX, 1 );
		$blockNative = static function ( callable $operation ) use ( $draft, $readDraft, $before, $prior, $check, &$sentinelHit ): void {
			$blocked = false;
			try {
				$operation();
			} catch ( Error $error ) {
				$blocked = ! $sentinelHit && esc_html__( 'Checkout is temporarily unavailable for this cart. Please return to your cart.', 'tradematrix' ) === $error->getMessage();
			}
			$check( $blocked, 'Protected draft operation did not stop at the TradeMatrix guard.' );
			$check( $draft === $readDraft() && $before === $prior(), 'A protected draft denial changed stored native or checkout rows.' );
		};
		try {
			$blockNative( static fn () => ( new WC_Order( $baselineDraftId ) )->payment_complete() );
			$blockNative( static function () use ( $baselineDraftId ): void {
				$candidate = new WC_Order( $baselineDraftId );
				$candidate->set_status( 'processing' );
				$candidate->save();
			} );
			$blockNative( static function () use ( $baselineDraftId ): void {
				$candidate = new WC_Order( $baselineDraftId );
				$candidate->set_date_paid( time() );
				$candidate->save();
			} );
			$heldDraftRegression = 'direct_completion_status_and_paid_date_denied';
		} finally {
			remove_action( 'woocommerce_pre_payment_complete', $sentinel, PHP_INT_MIN + 1 );
			remove_action( 'woocommerce_before_order_object_save', $saveSentinel, PHP_INT_MAX );
		}
	}

	$admin = get_user_by( 'login', 'tmx_browser_admin' );
	$check( $admin instanceof WP_User && Authorization::settings( $admin->ID ), 'Missing scoped synthetic operator.' );
	$settings = new SettingsService( Authorization::settings(...) );
	wp_set_current_user( $admin->ID );
	$state = $settings->get( $admin->ID );
	$binding = [ 'currency' => 'USD', 'decimals' => 2 ];
	$check( ! $state['enabled_requested'] && $state['review_required'] && $binding === $state['binding'], 'Unsafe receipt clone starting authority.' );
	$change = static function ( array $input ) use ( $settings, $admin ): void {
		$view = $settings->get( $admin->ID );
		$settings->update( $admin->ID, $view['epoch'], wp_generate_uuid4(), $view['revision'], $input );
	};
	$label = 'tmx-receipt-' . bin2hex( random_bytes( 6 ) );
	$customer = wp_insert_user( [
		'user_login' => $label,
		'user_pass'  => wp_generate_password( 48 ),
		'user_email' => $label . '@example.test',
		'role'       => 'customer',
	] );
	$check( is_int( $customer ) && $customer > 0, 'Could not create a scoped synthetic shopper.' );
	$groups = new GroupService();
	$membership = $groups->get( $admin->ID, $customer );
	$groups->assign( $admin->ID, $customer, $membership['epoch'], wp_generate_uuid4(), $membership['token'], 'standard' );
	$store = new QuoteStore( $db, $tables );
	$results = [];

	try {
		$change( [ 'acknowledge_binding' => $binding ] );
		$change( [ 'enabled' => true ] );
		wp_set_current_user( $customer );
		$shopper = ( new Shopper() )->read( true );
		$check( 'standard' === $shopper['group'], 'Missing synthetic shopper authority.' );
		$epoch = hex2bin( $shopper['epoch'] );
		$revision = $shopper['revision'];

		foreach ( [
			[ 'zero', 'classic', '0', '0.00', null ],
			[ 'paid', 'blocks', '1250', '12.50', 'tmx_phase3c_probe' ],
		] as $index => [ $branch, $channel, $minor, $total, $gateway ] ) {
			$owner = $probeOwners[ $index ];
			$cart = random_bytes( 32 );
			$material = random_bytes( 32 );
			$quote = $store->issue( $owner, $epoch, $channel, $revision, $cart, $material, $shopper );
			$fence = $store->claim( $quote, $owner, $epoch, $channel, $revision, $cart, $material, $shopper );
			$order = new WC_Order();
			$order->set_status( 'checkout-draft' );
			$order->set_created_via( 'tmx-checkout-receipts-probe' );
			$order->set_customer_id( $customer );
			$order->set_currency( $binding['currency'] );
			$order->set_total( $total );
			$order->set_payment_method( $gateway ?? '' );
			$order->update_meta_data( '_tmx_held_checkout_fence_v1', hash( 'sha256', $fence ) );
			$id = $order->save();
			$check( $id > 0 && null === $order->get_last_save_error(), 'Receipt fixture draft could not be saved.' );
			$orderId = (string) $id;
			$verifyDraft = static function () use ( $id, $customer, $fence, $minor, $gateway, $check ): void {
				$persisted = new WC_Order( $id );
				$check( 'checkout-draft' === $persisted->get_status( 'edit' ) && $customer === $persisted->get_customer_id( 'edit' )
					&& hash( 'sha256', $fence ) === $persisted->get_meta( '_tmx_held_checkout_fence_v1', true, 'edit' )
					&& $minor === NativeAmount::minor( $persisted->get_total( 'edit' ), 2 )
					&& ( $gateway ?? '' ) === $persisted->get_payment_method( 'edit' )
					&& ! $persisted->is_paid() && ! $persisted->get_date_paid( 'edit' ) && '' === $persisted->get_transaction_id( 'edit' ),
					'The receipt fixture did not retain its protected, unpaid draft.'
				);
			};
			$verifyDraft();
			$store->bindOrder( $quote, $owner, $epoch, $revision, $fence, $orderId, $shopper );
			$deny( static fn () => $store->beginRun( $quote, $owner, $epoch, $revision, $fence, $orderId, $shopper, $minor, null === $gateway ? 'tmx_phase3c_probe' : null ), 'Invalid checkout execution boundary.' );
			$run = $store->beginRun( $quote, $owner, $epoch, $revision, $fence, $orderId, $shopper, $minor, $gateway );
			$deny( static fn () => $store->beginRun( $quote, $owner, $epoch, $revision, $fence, $orderId, $shopper, $minor, $gateway ), 'Checkout attempt cannot be authorized.' );
			$readRun = static fn (): ?array => $db->row(
				"SELECT order_id, branch, gateway, currency, price_decimals, amount_minor, state, evidence_digest, resolved_at
				FROM {$runs} WHERE fence = ? AND run_number = 1 AND run_id = ?",
				[ $fence, $run ]
			);
			$intent = $readRun();
			$check( null !== $intent && $orderId === (string) $intent['order_id']
				&& $branch === $intent['branch'] && $gateway === $intent['gateway']
				&& $binding['currency'] === $intent['currency'] && $binding['decimals'] === (int) $intent['price_decimals']
				&& $minor === (string) $intent['amount_minor'] && 'intent' === $intent['state']
				&& null === $intent['evidence_digest'] && null === $intent['resolved_at'],
				'Durable execution intent did not match the verified draft.'
			);
			$retryDenial = 'Checkout retry has no definitive prior no-charge outcome.';
			if ( 'paid' === $branch ) {
				$deny( static fn () => $store->retryRun( $owner, $epoch, $revision, $fence, $orderId, $run, $shopper, $minor ), $retryDenial );
			}
			$store->reconcileRun( $owner, $epoch, $fence, $orderId, $run, 'unknown', null );
			$store->reconcileRun( $owner, $epoch, $fence, $orderId, $run, 'unknown', null );
			$unknown = $readRun();
			$check( 'unknown' === $unknown['state'] && null === $unknown['evidence_digest'] && null === $unknown['resolved_at'], 'Unknown outcome acquired terminal authority.' );
			$deny( static fn () => $store->beginRun( $quote, $owner, $epoch, $revision, $fence, $orderId, $shopper, $minor, $gateway ), 'Checkout attempt cannot be authorized.' );
			if ( 'paid' === $branch ) {
				$deny( static fn () => $store->retryRun( $owner, $epoch, $revision, $fence, $orderId, $run, $shopper, $minor ), $retryDenial );
			}
			$verifyDraft();

			// This offline process never invoked a gateway or tried native completion.
			$evidence = hash( 'sha256', 'tmx-offline-receipt-probe:not-executed:' . $orderId . ':' . $branch, true );
			if ( 'zero' === $branch ) {
				$deny( static fn () => $store->reconcileRun( $owner, $epoch, $fence, $orderId, $run, 'declined', $evidence ), 'Checkout execution evidence does not match the attempt.' );
			}
			$store->reconcileRun( $owner, $epoch, $fence, $orderId, $run, 'not_executed', $evidence );
			$terminal = $readRun();
			$check( 'not_executed' === $terminal['state'] && $evidence === $terminal['evidence_digest'] && null !== $terminal['resolved_at'], 'Receipt terminal evidence was not persisted.' );
			$store->reconcileRun( $owner, $epoch, $fence, $orderId, $run, 'not_executed', $evidence );
			$deny( static fn () => $store->reconcileRun( $owner, $epoch, $fence, $orderId, $run, 'confirmed', $evidence ), 'Checkout execution already has a different terminal outcome.' );
			$deny( static fn () => $store->reconcileRun( $owner, $epoch, $fence, $orderId, $run, 'not_executed', random_bytes( 32 ) ), 'Checkout execution already has a different terminal outcome.' );
			$check( $terminal === $readRun() && 1 === (int) $db->row( "SELECT COUNT(*) AS total FROM {$runs} WHERE fence = ?", [ $fence ] )['total'],
				'Replay or denial changed the single terminal receipt.'
			);
			if ( 'zero' === $branch ) {
				$deny( static fn () => $store->retryRun( $owner, $epoch, $revision, $fence, $orderId, $run, $shopper, '1' ), $retryDenial );
				$retry = 'zero_denied';
			} else {
				$deny( static fn () => $store->retryRun( $owner, $epoch, $revision, $fence, $orderId, $run, $shopper, '1251' ), $retryDenial );
				$next = $store->retryRun( $owner, $epoch, $revision, $fence, $orderId, $run, $shopper, $minor );
				$check( 32 === strlen( $next ) && $next !== $run, 'Retry reused the earlier invocation ID.' );
				$deny( static fn () => $store->retryRun( $owner, $epoch, $revision, $fence, $orderId, $run, $shopper, $minor ), $retryDenial );
				$verifyDraft();
				$retryEvidence = hash( 'sha256', 'tmx-offline-receipt-probe:retry-not-executed:' . $orderId, true );
				$store->reconcileRun( $owner, $epoch, $fence, $orderId, $next, 'not_executed', $retryEvidence );
				$retryRow = $db->row(
					"SELECT order_id, branch, gateway, currency, price_decimals, amount_minor, state, evidence_digest, resolved_at
					FROM {$runs} WHERE fence = ? AND run_number = 2 AND run_id = ?",
					[ $fence, $next ]
				);
				$check( null !== $retryRow && $orderId === (string) $retryRow['order_id'] && 'paid' === $retryRow['branch']
					&& $gateway === $retryRow['gateway'] && $minor === (string) $retryRow['amount_minor']
					&& $binding['currency'] === $retryRow['currency'] && $binding['decimals'] === (int) $retryRow['price_decimals']
					&& 'not_executed' === $retryRow['state'] && $retryEvidence === $retryRow['evidence_digest']
					&& null !== $retryRow['resolved_at'] && $terminal === $readRun()
					&& 2 === (int) $db->row( "SELECT COUNT(*) AS total FROM {$runs} WHERE fence = ?", [ $fence ] )['total'],
					'Retry changed frozen authority, the old receipt, or invocation count.'
				);
				$retry = 'matching_paid_sequence_two';
			}
			$check( $fence === $db->row( "SELECT active_fence FROM {$owners} WHERE owner_digest = ?", [ $owner ] )['active_fence'], 'Receipt reconciliation released the owner fence.' );
			$verifyDraft();
			$results[ $branch ] = [
				'draft_preserved'  => true,
				'unique_receipt'   => true,
				'unknown_retained' => true,
				'exact_replay'     => true,
				'conflict_denied'  => true,
				'fence_retained'   => true,
				'retry'            => $retry,
			];
		}
	} finally {
		wp_set_current_user( $admin->ID );
		try {
			$change( [ 'enabled' => false ] );
		} finally {
			$schema->install( $binding['currency'], $binding['decimals'] );
		}
		$check( $before === $prior(), 'The probe changed a pre-existing checkout record.' );
		$final = $settings->get( $admin->ID );
		$check( ! $final['enabled_requested'] && $final['review_required'], 'Receipt clone did not return to disabled with review.' );
	}

	echo wp_json_encode( [
		'schema_version'         => Schema::VERSION,
		'receipts'               => $results,
		'gateway_invoked'        => false,
		'native_completion_run'  => false,
		'held_draft_regression'   => $heldDraftRegression,
		'prior_records_preserved' => true,
		'final_disabled_review'  => true,
	], JSON_THROW_ON_ERROR ), PHP_EOL;
} finally {
	$db->close();
}
