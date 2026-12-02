<?php

declare(strict_types=1);

namespace SabbirTechLabs\TradeMatrix\Admin;

final class Notices {
	public static function error( string $message ): void {
		add_action(
			'admin_notices',
			static function () use ( $message ): void {
				if ( current_user_can( 'activate_plugins' ) ) {
					echo '<div class="notice notice-error"><p>' . esc_html( $message ) . '</p></div>';
				}
			}
		);
	}
}
