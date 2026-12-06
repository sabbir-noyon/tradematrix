<?php
/**
 * Observer interleavings against an explicitly enabled, loopback-only test lane.
 *
 * @package TradeMatrix
 */

use SabbirTechLabs\TradeMatrix\Application\Rules\RuleException;
use SabbirTechLabs\TradeMatrix\Application\Rules\RuleService;
use SabbirTechLabs\TradeMatrix\Application\Rules\SettingsService;
use SabbirTechLabs\TradeMatrix\Application\Security\Authorization;
use SabbirTechLabs\TradeMatrix\Infrastructure\Database\Connection;
use SabbirTechLabs\TradeMatrix\Infrastructure\Database\Tables;
use SabbirTechLabs\TradeMatrix\Infrastructure\Rules\RuleStore;
use function SabbirTechLabs\TradeMatrix\Tests\Integration\actor;
use function SabbirTechLabs\TradeMatrix\Tests\Integration\check;
use function SabbirTechLabs\TradeMatrix\Tests\Integration\nativePrices;
use function SabbirTechLabs\TradeMatrix\Tests\Integration\readEvidence;
use function SabbirTechLabs\TradeMatrix\Tests\Integration\receiptCount;
use function SabbirTechLabs\TradeMatrix\Tests\Integration\request;
use function SabbirTechLabs\TradeMatrix\Tests\Integration\requireTestSite;
use function SabbirTechLabs\TradeMatrix\Tests\Integration\sampleRule;
use function SabbirTechLabs\TradeMatrix\Tests\Integration\writeEvidence;

require_once dirname( __DIR__ ) . '/Integration/Support.php';
requireTestSite();
check(
	in_array( DB_NAME . '@' . DB_HOST, [ 'tmx_current@127.0.0.1:13781', 'tmx_minimum@127.0.0.1:13782' ], true ),
	'Use an established synthetic integration lane.'
);

$action    = $args[0] ?? '';
$directory = $args[1] ?? '';
$admin     = actor( 'lane_admin', 'administrator' )->ID;
$settings  = new SettingsService( Authorization::settings(...) );
$rules     = new RuleService( Authorization::rules(...) );
$currency  = 'woocommerce_currency';
$precision = 'woocommerce_price_num_decimals';

$read = static function () use ( $admin, $settings ): array {
	$db = Connection::open();
	try {
		$store = new RuleStore( $db, Tables::forSite() );
		$raw   = $store->config();
	} finally {
		$db->close();
	}
	$view = $settings->get( $admin );
	check( array_key_exists( 'binding_pending_token', $raw ), 'The deployed observation schema is missing.' );
	check( $view['revision'] === (string) $raw['pricing_revision'], 'Independent durable read sees different revision.' );
	check( ! $view['enabled'] && ! $view['enabled_requested'], 'The observation suite requires disabled configuration.' );
	return [
		'view'    => $view,
		'pending' => $raw['binding_pending_token'] !== null,
		'review'  => (bool) $raw['review_required'],
	];
};

$reject = static function ( Closure $work, string $purpose ): void {
	try {
		$work();
	} catch ( RuleException $error ) {
		check( in_array( $error->httpStatus, [ 409, 503 ], true ), "Unexpected status for $purpose." );
		return;
	}
	throw new RuntimeException( "Unexpectedly accepted $purpose." );
};

$acknowledge = static function ( array $status, array $binding, string $uuid ) use ( $settings, $admin ): array {
	return $settings->update(
		$admin,
		$status['view']['epoch'],
		$uuid,
		$status['view']['revision'],
		[ 'acknowledge_binding' => $binding ]
	);
};

if ( 'prepare' === $action ) {
	nativePrices();
	$state = $read();
	check( ! $state['pending'], 'A prior observation needs reconciliation before starting this suite.' );
	$binding = $state['view']['current_binding'];
	check( $binding === [ 'currency' => 'USD', 'decimals' => 2 ], 'Expected the established USD/2 fixture.' );
	if ( $state['view']['review_required'] ) {
		$acknowledge( $state, $binding, wp_generate_uuid4() );
	}
	$state   = $read();
	$created = $rules->create(
		$admin,
		$state['view']['epoch'],
		wp_generate_uuid4(),
		sampleRule( 'Binding observation fixture ' . wp_generate_uuid4(), 'active' )
	);
	$before = $read();
	writeEvidence( $directory, 'phase3a-seed.json', [
		'id'       => $created['id'],
		'revision' => $before['view']['revision'],
		'binding'  => $binding,
	] );
	return;
}

$seed = readEvidence( $directory, 'phase3a-seed.json' );
$base = $seed['binding'];

$pause = static function ( string $marker, string $option, mixed $expected ) use ( $directory, $read ): void {
	$status = $read();
	check( $status['pending'] && $status['review'], 'The worker reached its barrier without durable protection.' );
	check( (string) get_option( $option ) === (string) $expected, 'The option does not match the established barrier.' );
	writeEvidence( $directory, $marker . '-ready.json', [
		'pid'      => getmypid(),
		'revision' => $status['view']['revision'],
	] );
	$limit = hrtime( true ) + 40_000_000_000;
	while ( hrtime( true ) < $limit ) {
		if ( is_file( $directory . DIRECTORY_SEPARATOR . $marker . '-release.json' ) ) {
			return;
		}
		usleep( 25_000 );
	}
	throw new RuntimeException( 'The controlled option writer did not receive its barrier signal.' );
};

if ( in_array( $action, [ 'race', 'before-sql', 'after-sql' ], true ) ) {
	$option = 'race' === $action ? $currency : $precision;
	$target = 'race' === $action ? 'EUR' : '3';
	if ( 'after-sql' === $action ) {
		add_action( 'updated_option', static function ( string $name ) use ( $option, $target, $pause ): void {
			if ( $name === $option ) {
				$pause( 'after-sql', $option, $target );
			}
		}, PHP_INT_MIN );
	} else {
		add_action( 'update_option', static function ( string $name, mixed $old ) use ( $action, $option, $pause ): void {
			if ( $name === $option ) {
				$pause( $action, $option, $old );
			}
		}, PHP_INT_MAX, 2 );
	}
	check( update_option( $option, $target ), 'The supported synthetic option write did not persist.' );
	return;
}

if ( 'contend' === $action ) {
	$state = $read();
	check( $state['pending'] && $state['review'] && 'USD' === get_option( $currency ), 'The competing process missed the pre-SQL barrier.' );
	check( (int) $state['view']['revision'] === (int) $seed['revision'] + 1, 'Reservation did not advance exactly one revision.' );
	$uuid = wp_generate_uuid4();
	$reject( static fn () => $acknowledge( $state, $base, $uuid ), 'fresh-revision acknowledgement while pending' );
	check( 0 === receiptCount( $uuid ), 'Rejected acknowledgement left a receipt.' );
	$preview = request( $admin, 'POST', '/simulate', 200, [
		'product_id' => (string) wc_get_product_id_by_sku( 'p0b-simple' ),
		'qty'        => 2,
		'mode'       => 'catalog',
		'group'      => 'standard',
	] )->get_data();
	check( 'binding_review_required' === $preview['reason'] && 'rejected' === $preview['outcome'],
		'An unresolved observation did not fail the simulator closed.' );
	$blocked = false;
	try {
		$blocked = ! update_option( $currency, 'GBP' );
	} catch ( RuntimeException ) {
		$blocked = true;
	}
	check( $blocked && 'USD' === get_option( $currency ) && $read() === $state, 'A competing option write changed protected state.' );
	writeEvidence( $directory, 'race-contender.json', [ 'pid' => getmypid(), 'revision' => $state['view']['revision'] ] );
	echo "Pending reservation refused a fresh-revision acknowledgement and a competing native update. The read-only simulator reported binding review required.\n";
	return;
}

if ( 'reverse-currency' === $action ) {
	$state = $read();
	check( 'EUR' === get_option( $currency ) && $state['review'] && ! $state['pending'], 'The completed native currency update did not preserve review.' );
	check( (int) $state['view']['revision'] === (int) $seed['revision'] + 2, 'Observation completion did not advance its own revision.' );
	$stale = $state;
	$stale['view']['revision'] = $seed['revision'];
	$uuid = wp_generate_uuid4();
	$reject( static fn () => $acknowledge( $stale, [ 'currency' => 'EUR', 'decimals' => 2 ], $uuid ), 'stale acknowledgement' );
	check( 0 === receiptCount( $uuid ), 'Stale acknowledgement left a receipt.' );
	$uuid = wp_generate_uuid4();
	$reject( static fn () => $acknowledge( $state, [ 'currency' => 'EUR', 'decimals' => 2 ], $uuid ), 'acknowledgement with an incompatible fixed rule' );
	check( 0 === receiptCount( $uuid ), 'Incompatible binding acknowledgement left a receipt.' );
	check( update_option( $currency, 'USD' ), 'The supported currency reversal failed.' );
	$reversed = $read();
	check( $reversed['review'] && ! $reversed['pending']
		&& $base === $reversed['view']['binding'] && $base === $reversed['view']['current_binding'],
		'Returning to USD incorrectly restored the prior authority.' );
	check( ! update_option( $currency, 'USD' ) && $read() === $reversed, 'A same-value update unexpectedly changed revision or review state.' );
	$nativePrecision = apply_filters( 'woocommerce_admin_settings_sanitize_option_woocommerce_price_num_decimals', '2', [ 'id' => $precision ], '2' );
	check( 2 === $nativePrecision && ! update_option( $precision, $nativePrecision, 'yes' ) && $read() === $reversed,
		'An unchanged precision from the native WooCommerce sanitizer unexpectedly reserved an observation.' );
	$rejectBeforeWrite = static fn ( mixed $desired, mixed $previous ): mixed => $previous;
	add_filter( 'pre_update_option_' . $currency, $rejectBeforeWrite, PHP_INT_MAX, 2 );
	try {
		check( ! update_option( $currency, 'EUR' ) && $read() === $reversed, 'A value rejected by native filters unexpectedly reserved an observation.' );
	} finally {
		remove_filter( 'pre_update_option_' . $currency, $rejectBeforeWrite, PHP_INT_MAX );
	}
	$acknowledge( $reversed, $base, wp_generate_uuid4() );
	echo "USD to EUR to USD retained review. Stale or unsafe acknowledgement, same-value updates, and prefilter rejection behaved as expected.\n";
	return;
}

if ( 'verify-pending' === $action ) {
	$case = $args[2] ?? '';
	check( in_array( $case, [ 'before-sql', 'after-sql', 'reject-write' ], true ), 'Invalid pending-state case.' );
	$state = $read();
	$expected = 'after-sql' === $case ? '3' : '2';
	check( $state['pending'] && $state['review'] && $expected === (string) get_option( $precision ),
		'Independent process observed unexpected durable pending or native decimal state.' );
	$uuid = wp_generate_uuid4();
	$reject( static fn () => $acknowledge( $state, $base, $uuid ), 'acknowledgement after interrupted or rejected native write' );
	check( 0 === receiptCount( $uuid ), 'Pending recovery check left a receipt.' );
	echo "Durable pending state survived $case with native decimals $expected.\n";
	return;
}

if ( 'after-recovery' === $action ) {
	$state = $read();
	check( ! $state['pending'] && $state['review'] && $state['view']['binding'] === $base,
		'Operator reconciliation changed bound money or cleared review.' );
	if ( '3' === (string) get_option( $precision ) ) {
		check( update_option( $precision, '2' ), 'The supported precision reversal failed.' );
		$state = $read();
		check( $state['review'] && ! $state['pending'] && $state['view']['current_binding'] === $base,
			'Returning configured precision to 2 incorrectly restored authority.' );
	}
	$acknowledge( $state, $base, wp_generate_uuid4() );
	check( ! $read()['review'], 'Explicit acknowledgement did not settle review on the unchanged original binding.' );
	return;
}

if ( 'reject-write' === $action ) {
	global $wpdb;
	$targeted = false;
	$prefix   = 'UPDATE ' . chr( 96 ) . $wpdb->options . chr( 96 ) . ' SET ';
	$filter   = static function ( string $sql ) use ( $prefix, $precision, &$targeted ): string {
		if ( str_starts_with( $sql, $prefix ) && str_contains( $sql, "'" . $precision . "'" ) ) {
			$targeted = true;
			return $sql . ' AND 1 = 0';
		}
		return $sql;
	};
	add_filter( 'query', $filter, PHP_INT_MAX );
	try {
		check( ! update_option( $precision, '3' ) && $targeted, 'The test did not reject the actual native UPDATE.' );
	} finally {
		remove_filter( 'query', $filter, PHP_INT_MAX );
	}
	return;
}

if ( 'unavailable' === $action ) {
	global $wpdb;
	$before = $read();
	check( ! $before['pending'] && '2' === (string) get_option( $precision ), 'Unexpected unavailable-observer fixture state.' );
	check( $wpdb->dbh->begin_transaction(), 'The owned native WordPress test session could not begin its transaction.' );
	try {
		try {
			$blocked = ! update_option( $precision, '3' );
		} catch ( RuntimeException ) {
			$blocked = true;
		}
		check( $blocked && '2' === (string) get_option( $precision ), 'Native write proceeded when observation storage was unavailable.' );
	} finally {
		$wpdb->dbh->rollback();
	}
	check( $read() === $before, 'Failed reservation unexpectedly changed durable observation state.' );
	echo "An unavailable observer refused the native update before persistence.\n";
	return;
}

if ( 'finish' === $action ) {
	$state = $read();
	$foreignEffective = static fn (): string => 'EUR';
	add_filter( 'pre_option_' . $currency, $foreignEffective );
	try {
		$filtered = $read();
		check( $filtered['view']['current_binding'] === null && $filtered['view']['review_required']
			&& ! $filtered['review'] && ! $filtered['pending']
			&& $filtered['view']['revision'] === $state['view']['revision'],
			'A filter-only disagreement appeared authoritative or modified persistent state.' );
		$uuid = wp_generate_uuid4();
		$reject( static fn () => $acknowledge( $filtered, [ 'currency' => 'EUR', 'decimals' => 2 ], $uuid ), 'filter-only acknowledgement' );
		check( 0 === receiptCount( $uuid ), 'An effective-only binding created an acknowledgement receipt.' );
	} finally {
		remove_filter( 'pre_option_' . $currency, $foreignEffective );
	}
	$rule = $rules->get( $admin, $seed['id'] )['rule'];
	check( $rule['binding'] === $base && '3.00' === $rule['body']['tiers'][1]['value'], 'The stored fixed amount or binding changed.' );
	$rules->archive( $admin, $state['view']['epoch'], wp_generate_uuid4(), $seed['id'], $rule['version'] );
	check( ! $read()['pending'] && ! $read()['review'], 'The suite left unexpected pending or review state.' );
	nativePrices();
	echo "Filter-only authority was rejected and existing fixed amount and binding were preserved. Lane finished disabled at USD/2.\n";
	return;
}

throw new InvalidArgumentException( 'Unknown synthetic monetary-observation test action.' );
