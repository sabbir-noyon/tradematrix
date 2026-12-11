<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use SabbirTechLabs\TradeMatrix\Infrastructure\Cart\QuantityInput;

final class QuantityInputTest extends TestCase {
	public function testMissingDefaultAndExplicitMalformedQuantitiesDiffer(): void {
		$request = $_REQUEST;
		$post = $_POST;
		try {
			$_POST = [];
			$_REQUEST = [ 'add-to-cart' => '15' ];
			$default = new QuantityInput();
			$default->classic();
			self::assertFalse( $default->unsafe() );
			foreach ( [ null, [ '1' ], '1.5', '10001', '0' ] as $quantity ) {
				$_REQUEST['quantity'] = $quantity;
				$input = new QuantityInput();
				$input->classic();
				self::assertTrue( $input->unsafe() );
			}
		} finally {
			$_REQUEST = $request;
			$_POST = $post;
		}
	}
}
