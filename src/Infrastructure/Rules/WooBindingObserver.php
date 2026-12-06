<?php
/**
 * Reserve a durable safety record before a native WooCommerce binding write.
 *
 * @package TradeMatrix
 */

declare(strict_types=1);

namespace SabbirTechLabs\TradeMatrix\Infrastructure\Rules;

use Closure;
use RuntimeException;
use Throwable;
use SabbirTechLabs\TradeMatrix\Infrastructure\Database\Connection;
use SabbirTechLabs\TradeMatrix\Infrastructure\Database\Schema;
use SabbirTechLabs\TradeMatrix\Infrastructure\Database\Tables;

final class WooBindingObserver {

	private ?array $reservation = null;

	public function register(): void {
		add_filter( 'pre_update_option', $this->preserveUnchangedDecimals(...), PHP_INT_MAX, 3 );
		// These actions run at the actual Core write boundaries, after filters and equality checks.
		add_action( 'update_option', $this->beforeUpdate(...), PHP_INT_MAX, 3 );
		add_action( 'add_option', $this->beforeAdd(...), PHP_INT_MAX, 2 );
		add_action( 'delete_option', $this->beforeDelete(...), PHP_INT_MAX, 1 );
		add_action( 'updated_option', $this->afterUpdate(...), PHP_INT_MAX, 1 );
		add_action( 'added_option', $this->afterAdd(...), PHP_INT_MAX, 1 );
		add_action( 'deleted_option', $this->afterDelete(...), PHP_INT_MAX, 1 );
	}

	public function preserveUnchangedDecimals( mixed $value, string $option, mixed $old ): mixed {
		// WooCommerce's admin sanitizer returns an integer while Core stores a string.
		// Return the existing type only when both represent exactly the same stored bytes.
		if ( WooBinding::DECIMALS_OPTION === $option
			&& ( is_int( $value ) || is_string( $value ) )
			&& ( is_int( $old ) || is_string( $old ) )
			&& (string) $value === (string) $old ) {
			return $old;
		}
		return $value;
	}

	public function beforeUpdate( string $option, mixed $old, mixed $value ): void {
		$this->reserve( 'update', $option, $value );
	}

	public function beforeAdd( string $option, mixed $value ): void {
		$this->reserve( 'add', $option, $value );
	}

	public function beforeDelete( string $option ): void {
		$this->reserve( 'delete', $option, null );
	}

	public function afterUpdate( string $option ): void {
		$this->settle( 'update', $option );
	}

	public function afterAdd( string $option ): void {
		$this->settle( 'add', $option );
	}

	public function afterDelete( string $option ): void {
		$this->settle( 'delete', $option );
	}

	private function reserve( string $event, string $option, mixed $value ): void {
		if ( ! in_array( $option, array( WooBinding::CURRENCY_OPTION, WooBinding::DECIMALS_OPTION ), true ) ) {
			return;
		}

		try {
			if ( null !== $this->reservation ) {
				throw new RuntimeException( 'The previous option write has not been confirmed.' );
			}

			$token    = random_bytes( 16 );
			$expected = 'delete' === $event ? null : (string) maybe_serialize( $value );
			$this->transaction(
				static function ( RuleStore $store, array $config ) use ( $token ): void {
					$store->beginBindingObservation( $config, $token );
				}
			);

			$this->reservation = array(
				'event'    => $event,
				'option'   => $option,
				'expected' => $expected,
				'token'    => $token,
			);
		} catch ( Throwable $error ) {
			// A commit can have succeeded without acknowledgement. Never proceed or blindly retry.
			throw new RuntimeException( 'TradeMatrix could not safely observe the WooCommerce monetary option change. The write was stopped before persistence.' );
		}
	}

	private function settle( string $event, string $option ): void {
		$reservation = $this->reservation;
		if ( null === $reservation || $event !== $reservation['event'] || $option !== $reservation['option'] ) {
			return;
		}

		try {
			$this->transaction(
				static function ( RuleStore $store, array $config ) use ( $reservation, $option ): void {
					$token = $config['binding_pending_token'];
					if ( ! is_string( $token ) || ! hash_equals( $token, $reservation['token'] )
						|| ( $store->bindingOptions()[ $option ] ?? null ) !== $reservation['expected'] ) {
						throw new RuntimeException( 'The native option write could not be confirmed.' );
					}

					$store->clearBindingObservation( $config, $token );
				}
			);
			$this->reservation = null;
		} catch ( Throwable $error ) {
			// Core already persisted this write. Keep the pending state for drained operator recovery.
		}
	}

	private function transaction( Closure $work ): void {
		$db = Connection::open();
		try {
			$tables = Tables::forSite();
			( new Schema( $db, $tables ) )->assertReady();
			$store = new RuleStore( $db, $tables );
			$db->transaction( static fn () => $work( $store, $store->config( true ) ) );
		} finally {
			$db->close();
		}
	}
}
