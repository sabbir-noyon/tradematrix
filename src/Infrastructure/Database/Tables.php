<?php

declare(strict_types=1);

namespace SabbirTechLabs\TradeMatrix\Infrastructure\Database;

final class Tables {

	public const V2_KEYS = array(
		'config',
		'rules',
		'rule_groups',
		'rule_targets',
		'rule_tiers',
		'mutations',
		'group_state',
		'group_audit',
	);

	public const V3_CHECKOUT_KEYS = array( 'checkout_owner', 'checkout_quote' );
	public const V3_KEYS = [ ...self::V2_KEYS, ...self::V3_CHECKOUT_KEYS ];
	public const CHECKOUT_KEYS = [ ...self::V3_CHECKOUT_KEYS, 'checkout_run' ];
	public const KEYS = [ ...self::V3_KEYS, 'checkout_run' ];

	public function __construct(
		private readonly string $prefix,
		private readonly string $collation = 'utf8mb4_unicode_ci'
	) {
		if (
			! preg_match( '/\A[A-Za-z0-9_]+\z/', $prefix )
			|| strlen( $prefix . 'tmx_checkout_owner' ) > 64
			|| ! preg_match( '/\Autf8mb4_[a-z0-9_]+\z/', $collation )
		) {
			throw new SchemaException( 'The site table prefix or collation is unsupported.' );
		}
	}

	public static function forSite(): self {
		global $wpdb;
		if ( ! $wpdb instanceof \wpdb || $wpdb->charset !== 'utf8mb4' ) {
			throw new SchemaException( 'The site character set is unsupported.' );
		}

		$collation = $wpdb->collate === '' ? 'utf8mb4_unicode_ci' : $wpdb->collate;
		return new self( $wpdb->prefix, $collation );
	}

	public function raw( string $key ): string {
		if ( ! in_array( $key, self::KEYS, true ) ) {
			throw new SchemaException( 'The requested table is outside the TradeMatrix schema.' );
		}

		return $this->prefix . 'tmx_' . $key;
	}

	public function name( string $key ): string {
		return self::quote( $this->raw( $key ) );
	}

	public function collation(): string {
		return $this->collation;
	}

	public function sitePrefix(): string {
		return $this->prefix;
	}

	public function siteName( string $key ): string {
		if ( ! in_array( $key, array( 'options', 'posts', 'terms', 'term_taxonomy', 'term_relationships', 'users', 'usermeta' ), true ) ) {
			throw new SchemaException( 'The WordPress table is outside the supported site table set.' );
		}

		return self::quote( $this->prefix . $key );
	}

	public static function quote( string $identifier ): string {
		if ( ! preg_match( '/\A[A-Za-z0-9_]{1,64}\z/', $identifier ) ) {
			throw new SchemaException( 'Invalid database identifier.' );
		}

		return chr( 96 ) . $identifier . chr( 96 );
	}
}
