<?php
/** Prove direct QuoteStore contention in the designated disposable v3 database. */
declare(strict_types=1);

use SabbirTechLabs\TradeMatrix\Application\Cart\Shopper;
use SabbirTechLabs\TradeMatrix\Application\Rules\SettingsService;
use SabbirTechLabs\TradeMatrix\Application\Security\Authorization;
use SabbirTechLabs\TradeMatrix\Application\Security\GroupService;
use SabbirTechLabs\TradeMatrix\Domain\Checkout\AttemptOutcome;
use SabbirTechLabs\TradeMatrix\Domain\Checkout\QuoteReference;
use SabbirTechLabs\TradeMatrix\Infrastructure\Checkout\QuoteStore;
use SabbirTechLabs\TradeMatrix\Infrastructure\Database\Connection;
use SabbirTechLabs\TradeMatrix\Infrastructure\Database\Schema;
use SabbirTechLabs\TradeMatrix\Infrastructure\Database\Tables;
use SabbirTechLabs\TradeMatrix\Infrastructure\Rules\RuleStore;

if ( PHP_SAPI !== 'cli' || ! defined( 'TMX_QUOTE_OFFLINE_PROBE' ) || ! TMX_QUOTE_OFFLINE_PROBE
	|| DB_NAME !== 'tmxv3probecurrentda98e3a789ee' || DB_USER !== DB_NAME
	|| DB_HOST !== '127.0.0.1:13781' || 'local' !== wp_get_environment_type() ) {
	throw new RuntimeException( 'Use the designated current disposable v3 scope.' );
}

$db = Connection::open();
$tables = Tables::forSite();
$store = new QuoteStore( $db, $tables );
$connectionId = (int) $db->row( 'SELECT CONNECTION_ID() AS id' )['id'];
$readJson = static fn ( $pipe ): array => json_decode( fgets( $pipe ), true, 16, JSON_THROW_ON_ERROR );
$sendJson = static function ( $pipe, array $message ): void {
	fwrite( $pipe, json_encode( $message, JSON_THROW_ON_ERROR ) . "\n" );
};
if ( 'worker' === ( $argv[1] ?? '' ) ) {
	$input = $readJson( STDIN );
	wp_set_current_user( $input['shopper'] );
	$shopper = ( new Shopper() )->read( true );
	$sendJson( STDOUT, [ 'pid' => getmypid(), 'connection' => $connectionId ] );
	$operation = fgets( STDIN );
	$authority = [ QuoteReference::parse( $input['quote'] ), hex2bin( $input['owner'] ), hex2bin( $shopper['epoch'] ), $input['channel'], $shopper['revision'], hex2bin( $input['cart'] ), hex2bin( $input['material'] ), $shopper ];
	if ( "reuse\n" === $operation ) {
		$sendJson( STDOUT, [ 'reused' => $store->reuse( ...$authority ) ] );
		return;
	}
	if ( "claim\n" !== $operation ) {
		throw new RuntimeException( 'Unknown worker command.' );
	}
	try {
		$fence = $store->claim( ...$authority );
		$sendJson( STDOUT, [ 'fence' => bin2hex( $fence ) ] );
	} catch ( UnexpectedValueException $error ) {
		if ( 'Checkout attempt cannot be authorized.' !== $error->getMessage() ) {
			throw $error;
		}
		$sendJson( STDOUT, [ 'denied' => true ] );
	}
	return;
}

$admin = get_user_by( 'login', 'lane_admin' )->ID;
wp_set_current_user( $admin );
$settings = new SettingsService( Authorization::settings(...) );
$read = static fn (): array => $settings->get( $admin );
$write = static function ( array $input ) use ( $settings, $admin, $read ): void {
	$state = $read();
	$settings->update( $admin, $state['epoch'], wp_generate_uuid4(), $state['revision'], $input );
};
$state = $read();
if ( $state['enabled_requested'] || ! $state['review_required'] || $state['binding'] !== [ 'currency' => 'USD', 'decimals' => 2 ] ) {
	throw new RuntimeException( 'Unexpected initial authority.' );
}
$groups = new GroupService();
$label = 'phase3c-overlap-' . bin2hex( random_bytes( 6 ) );
$customer = wp_insert_user( [ 'user_login' => $label, 'user_pass' => wp_generate_password( 48 ), 'user_email' => $label . '@example.test', 'role' => 'customer' ] );
if ( ! is_int( $customer ) ) {
	throw new RuntimeException( 'Could not create a scoped shopper.' );
}
$assign = static function ( string $group ) use ( $groups, $admin, $customer ): void {
	$view = $groups->get( $admin, $customer );
	$groups->assign( $admin, $customer, $view['epoch'], wp_generate_uuid4(), $view['token'], $group );
};
$workers = [];
$owner = random_bytes( 32 );
$cart = random_bytes( 32 );
$material = random_bytes( 32 );
$readPrior = static fn () => $db->row( 'SELECT * FROM ' . $tables->name( 'checkout_quote' ) . ' WHERE order_id = 999999' );
$prior = $readPrior();
if ( null === $prior ) {
	throw new RuntimeException( 'The protected fixture is missing.' );
}
$readPriorOwner = static fn () => $db->row( 'SELECT * FROM ' . $tables->name( 'checkout_owner' ) . ' WHERE owner_digest = ?', [ $prior['owner_digest'] ] );
$priorOwner = $readPriorOwner();
$winner = null;
$reuseRace = 'reuse-claim' === ( $argv[1] ?? '' );
$reused = null;
try {
	$assign( 'standard' );
	$write( [ 'acknowledge_binding' => $state['binding'] ] );
	$write( [ 'enabled' => true ] );
	wp_set_current_user( $customer );
	$shopper = ( new Shopper() )->read( true );
	foreach ( [ 'classic', 'blocks' ] as $channel ) {
		$quote = $store->issue( $owner, hex2bin( $shopper['epoch'] ), $channel, $shopper['revision'], $cart, $material, $shopper );
		$proc = proc_open( [ PHP_BINARY, '-c', php_ini_loaded_file(), $argv[0], 'worker' ], [ [ 'pipe', 'r' ], [ 'pipe', 'w' ], STDERR ], $pipes );
		if ( ! is_resource( $proc ) ) {
			throw new RuntimeException( 'Could not launch an independent worker.' );
		}
		$operation = $reuseRace && 'blocks' === $channel ? 'reuse' : 'claim';
		$workers[] = [ $proc, $pipes, $quote, $operation ];
		$sendJson( $pipes[0], [ 'shopper' => $customer, 'quote' => $quote->value(), 'owner' => bin2hex( $owner ), 'cart' => bin2hex( $cart ), 'material' => bin2hex( $material ), 'channel' => $channel ] );
	}
	$ready = array_map( static fn ( array $worker ): array => $readJson( $worker[1][1] ), $workers );
	$connections = array_column( $ready, 'connection' );
	if ( count( array_unique( array_column( $ready, 'pid' ) ) ) !== 2 || count( array_unique( $connections ) ) !== 2 || in_array( $connectionId, $connections, true ) ) {
		throw new RuntimeException( 'The workers did not use independent processes and sessions.' );
	}
	$db->transaction(
		static function () use ( $db, $tables, $workers, $connections ): void {
			( new RuleStore( $db, $tables ) )->config( true );
			foreach ( $workers as [ , $pipes, , $operation ] ) {
				fwrite( $pipes[0], $operation . "\n" );
			}
			$deadline = microtime( true ) + 10;
			do {
				$blocked = 0;
				foreach ( $db->rows( 'SELECT ID, INFO FROM information_schema.PROCESSLIST' ) as $row ) {
					if ( in_array( (int) $row['ID'], $connections, true ) && str_contains( (string) $row['INFO'], 'tmx_config' ) && str_contains( (string) $row['INFO'], 'FOR UPDATE' ) ) {
						++$blocked;
					}
				}
				if ( 2 === $blocked ) {
					return;
				}
				usleep( 20000 );
			} while ( microtime( true ) < $deadline );
			throw new RuntimeException( 'The coordinator did not observe both workers at the claim lock.' );
		}
	);
	$denials = 0;
	foreach ( $workers as [ , $pipes, $quote, $operation ] ) {
		$result = $readJson( $pipes[1] );
		if ( 'reuse' === $operation && is_bool( $result['reused'] ?? null ) ) {
			$reused = $result['reused'];
		} elseif ( 'claim' === $operation && isset( $result['fence'] ) && null === $winner ) {
			$winner = [ $quote, hex2bin( $result['fence'] ) ];
		} elseif ( true === ( $result['denied'] ?? false ) ) {
			++$denials;
		} else {
			$winner = null;
			throw new RuntimeException( 'Unexpected claim outcome; preserve the records.' );
		}
	}
	if ( null === $winner || ( $reuseRace ? ! is_bool( $reused ) || 0 !== $denials : 1 !== $denials ) ) {
		throw new RuntimeException( 'Expected one claim and one denial.' );
	}
	if ( $reuseRace && $store->reuse( $workers[1][2], $owner, hex2bin( $shopper['epoch'] ), 'blocks', $shopper['revision'], $cart, $material, $shopper ) ) {
		throw new RuntimeException( 'Reuse acquired authority after the owner was claimed.' );
	}
} finally {
	foreach ( $workers as [ $proc, $pipes ] ) {
		fclose( $pipes[0] );
		fclose( $pipes[1] );
		if ( proc_get_status( $proc )['running'] ) {
			proc_terminate( $proc );
		}
		proc_close( $proc );
	}
	if ( null !== $winner ) {
		$store->releaseBeforeOrder( $winner[0], $owner, $winner[1], AttemptOutcome::VerifiedNoOrderOrPayment, true );
	}
	wp_set_current_user( $admin );
	$write( [ 'enabled' => false ] );
	$assign( 'none' );
	( new Schema( $db, $tables ) )->install( 'USD', 2 );
}
if ( $prior !== $readPrior() || $priorOwner !== $readPriorOwner() || ! $read()['review_required'] || $read()['enabled_requested'] ) {
	throw new RuntimeException( 'The prior protected attempt changed.' );
}
echo json_encode( [
	'workers' => $ready,
	'observed_overlap' => true,
	'claims' => 1,
	'denials' => $denials,
	'concurrent_reuse_before_claim' => $reused,
	'post_claim_reuse_denied' => $reuseRace,
	'prior_attempt_unchanged' => true,
], JSON_THROW_ON_ERROR ), PHP_EOL;
