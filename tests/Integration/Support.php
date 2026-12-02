<?php
/**
 * Helpers for tests against a local WooCommerce installation.
 *
 * @package TradeMatrix
 */

declare(strict_types=1);

namespace SabbirTechLabs\TradeMatrix\Tests\Integration;

use RuntimeException;
use SabbirTechLabs\TradeMatrix\Infrastructure\Database\Connection;
use SabbirTechLabs\TradeMatrix\Infrastructure\Database\Tables;
use WP_REST_Request;
use WP_REST_Response;
use WP_User;

function check( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}

function requireLocalSite(): void {
	check(
		defined( 'WP_CLI' ) && WP_CLI && '1' === getenv( 'TRADEMATRIX_INTEGRATION' )
			&& 'local' === wp_get_environment_type()
			&& preg_match( '/\A127\.0\.0\.1:\d{1,5}\z/', DB_HOST ) === 1
			&& str_starts_with( home_url(), 'http://127.0.0.1:' )
			&& defined( 'WP_HTTP_BLOCK_EXTERNAL' ) && WP_HTTP_BLOCK_EXTERNAL
			&& ! function_exists( 'mail' ),
		'Use an explicitly enabled local synthetic test site with mail and external WordPress HTTP disabled.'
	);
}

function requireTestSite(): void {
	requireLocalSite();
	check( class_exists( Connection::class ) && defined( 'WC_VERSION' ), 'Activate TradeMatrix and WooCommerce before running the suite.' );
	check( '11.3.1' === WC_VERSION && PHP_VERSION_ID >= 80300 && 8 === PHP_INT_SIZE, 'Use a pinned x64 WooCommerce test lane.' );
}

function actor( string $login, string $role ): WP_User {
	$user = get_user_by( 'login', $login );
	check( $user instanceof WP_User && in_array( $role, $user->roles, true ), 'Required synthetic user fixture is missing.' );
	return $user;
}

function nativePrices(): array {
	$expected = [ 'p0b-simple' => '12.00', 'p0b-blue' => '18.00' ];
	$prices   = [];
	foreach ( $expected as $sku => $amount ) {
		$product = wc_get_product( wc_get_product_id_by_sku( $sku ) );
		check( (bool) $product, 'Expected synthetic WooCommerce product is missing.' );
		$prices[ $sku ] = [
			wc_format_decimal( $product->get_price( 'edit' ), 2 ),
			wc_format_decimal( $product->get_price(), 2 ),
		];
		check( [ $amount, $amount ] === $prices[ $sku ], 'Native product prices differ from their synthetic baseline.' );
	}
	return $prices;
}

function sampleRule( string $label, string $status = 'draft' ): array {
	$simple    = wc_get_product_id_by_sku( 'p0b-simple' );
	$variation = wc_get_product_id_by_sku( 'p0b-blue' );
	check( $simple > 0 && $variation > $simple, 'Synthetic simple and variation products are required.' );
	return [
		'label'      => $label,
		'status'     => $status,
		'priority'   => 12,
		'groups'     => [ 'standard', 'vip' ],
		'target'     => [ 'type' => 'product', 'ids' => [ (string) $simple, (string) $variation ] ],
		'mode'       => 'tiered',
		'allow_zero' => false,
		'tiers'      => [
			[ 'min_qty' => 2, 'kind' => 'percent', 'value' => '12.50' ],
			[ 'min_qty' => 10, 'kind' => 'amount_off', 'value' => '3.00' ],
		],
	];
}

function request(
	int $actor,
	string $method,
	string $route,
	int $status,
	?array $body = null,
	array $query = []
): WP_REST_Response {
	wp_set_current_user( $actor );
	$request = new WP_REST_Request( $method, '/tradematrix/v1' . $route );
	if ( $body !== null ) {
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( json_encode( $body, JSON_THROW_ON_ERROR ) );
	}
	$request->set_query_params( $query );
	$response = rest_do_request( $request );
	$actual   = $response->get_status();
	check( $actual === $status, "$method $route expected HTTP $status, received $actual." );
	return $response;
}

function receiptCount( string $uuid ): int {
	$db = Connection::open();
	try {
		$table = Tables::forSite()->name( 'mutations' );
		$row   = $db->row( "SELECT COUNT(*) AS total FROM {$table} WHERE operation_id = ?", [ hex2bin( str_replace( '-', '', $uuid ) ) ] );
		return (int) $row['total'];
	} finally {
		$db->close();
	}
}

function writeEvidence( string $directory, string $name, array $value ): void {
	$resolved = realpath( $directory );
	$project  = realpath( dirname( __DIR__, 2 ) );
	check( $resolved !== false && is_dir( $resolved ) && ! is_link( $directory ) && $project !== false, 'Evidence directory must already exist.' );
	$path = strtolower( str_replace( '\\', '/', $resolved ) );
	$root = strtolower( str_replace( '\\', '/', $project ) );
	check( $path !== $root && ! str_starts_with( $path, $root . '/' ), 'Keep integration test evidence outside product Git.' );
	check( preg_match( '/\A[a-z][a-z0-9-]+\.json\z/', $name ) === 1, 'Invalid evidence file name.' );
	$file = fopen( $resolved . DIRECTORY_SEPARATOR . $name, 'xb' );
	check( is_resource( $file ), 'Evidence file already exists or could not be opened.' );
	try {
		$json = json_encode( $value, JSON_THROW_ON_ERROR ) . PHP_EOL;
		check( fwrite( $file, $json ) === strlen( $json ) && fflush( $file ), 'Could not write evidence.' );
	} finally {
		fclose( $file );
	}
}

function readEvidence( string $directory, string $name ): array {
	$file = $directory . DIRECTORY_SEPARATOR . $name;
	check( is_file( $file ) && ! is_link( $file ), 'Expected evidence file is missing.' );
	return json_decode( file_get_contents( $file ), true, flags: JSON_THROW_ON_ERROR );
}
