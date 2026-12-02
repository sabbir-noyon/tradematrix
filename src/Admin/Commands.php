<?php

declare(strict_types=1);

namespace SabbirTechLabs\TradeMatrix\Admin;

use SabbirTechLabs\TradeMatrix\Application\Rules\SettingsService;
use SabbirTechLabs\TradeMatrix\Application\Security\Authorization;
use SabbirTechLabs\TradeMatrix\Application\Security\GroupService;
use SabbirTechLabs\TradeMatrix\Domain\RuleDefinition;
use Throwable;
use WP_CLI;

final class Commands {
	public static function register(): void {
		WP_CLI::add_command(
			'tradematrix rotate-epoch',
			static function ( array $args, array $options ): void {
				if ( $args !== [] || ( $options['writers-stopped'] ?? false ) !== true
					|| ! is_string( $options['expected-revision'] ?? null ) ) {
					WP_CLI::error( 'Drain all writers, then provide --writers-stopped and --expected-revision=<revision>.' );
				}
				try {
					$settings = new SettingsService( Authorization::settings(...) );
					$result = $settings->rotateEpoch( get_current_user_id(), $options['expected-revision'] );
					WP_CLI::line( wp_json_encode( $result ) );
				} catch ( Throwable $error ) {
					WP_CLI::error( 'TradeMatrix could not confirm the epoch rotation. Inspect settings before retrying.' );
				}
			},
			[ 'synopsis' => '--expected-revision=<revision> [--writers-stopped]' ]
		);
		WP_CLI::add_command(
			'tradematrix reconcile-group',
			static function ( array $args, array $options ): void {
				if ( count( $args ) !== 1 || ( $options['writers-stopped'] ?? false ) !== true ) {
					WP_CLI::error( 'Provide a customer ID and confirm all prior writers have stopped with --writers-stopped.' );
				}
				try {
					$id = (int) RuleDefinition::positiveId( $args[0] );
					$result = ( new GroupService() )->reconcileAfterDrain( get_current_user_id(), $id );
					WP_CLI::line( wp_json_encode( $result ) );
				} catch ( Throwable $error ) {
					WP_CLI::error( 'TradeMatrix could not confirm membership reconciliation. Inspect the pending operation before retrying.' );
				}
			},
			[ 'synopsis' => '<customer-id> [--writers-stopped]' ]
		);
	}
}
