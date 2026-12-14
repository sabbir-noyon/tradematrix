<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use SabbirTechLabs\TradeMatrix\Infrastructure\Cart\CartPricing;
use SabbirTechLabs\TradeMatrix\Infrastructure\Cart\CheckoutGuard;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class ClassicCheckoutHoldTest extends TestCase {
	private const BEFORE = 'woocommerce_before_checkout_process';
	private const VALIDATED = 'woocommerce_after_checkout_validation';
	private const CREATE = 'woocommerce_checkout_create_order';
	private const PROCESSED = 'woocommerce_checkout_order_processed';
	private const MESSAGE = 'Checkout is temporarily unavailable for this cart. Please return to your cart.';

	protected function setUp(): void {
		require_once dirname( __DIR__ ) . '/Support/ClassicCheckoutFixtures.php';
	}

	public function testUnaffectedClassicAllowsRegisteredCallbacks(): void {
		$this->registerGuard();
		$observed = false;
		add_action( self::PROCESSED, static function () use ( &$observed ): void {
			$observed = true;
		}, 0, 0 );

		ClassicCheckoutFixtures::run( self::BEFORE );
		ClassicCheckoutFixtures::run( self::VALIDATED, [], new WP_Error() );
		ClassicCheckoutFixtures::run( self::CREATE, new WC_Order(), [] );
		ClassicCheckoutFixtures::run( self::PROCESSED, 1, [], new WC_Order() );

		self::assertTrue( $observed );
	}

	public function testOrdinaryRestClosurePassesThroughTheCheckoutGuard(): void {
		$guard = new CheckoutGuard( new CartPricing() );
		$request = new WP_REST_Request();
		$handler = [ 'callback' => static fn () => [ 'ready' => true ] ];

		self::assertNull( $guard->beginRestCallback( null, $handler, $request ) );
		$response = ( $handler['callback'] )();
		self::assertSame( $response, $guard->finishRestCallback( $response, $handler, $request ) );
	}

	public function testEarlierAffectedCartRemainsHeldWithNoCurrentCart(): void {
		$this->registerGuard();
		WC()->cart = new WC_Cart( [ true ] );
		$this->assertHeld( static fn () => ClassicCheckoutFixtures::run( self::BEFORE ) );
		WC()->cart = null;

		$this->assertHeld( static fn () => ClassicCheckoutFixtures::run( self::BEFORE ) );
		$this->assertHeld( static fn () => ClassicCheckoutFixtures::run( self::CREATE, new WC_Order(), [] ) );
		$this->assertHeld( static fn () => ClassicCheckoutFixtures::run( self::PROCESSED, 1, [], new WC_Order() ) );
	}

	#[DataProvider('validationOutcomes')]
	public function testFirstAffectedObservationDuringValidationStaysHeld( bool $hasErrors ): void {
		$this->registerGuard();
		ClassicCheckoutFixtures::run( self::BEFORE );
		WC()->cart = new WC_Cart( [ true ] );
		$this->assertHeld( static fn () => ClassicCheckoutFixtures::run( self::VALIDATED, [], new WP_Error( $hasErrors ) ) );

		$this->assertHeld( static fn () => ClassicCheckoutFixtures::run( self::PROCESSED, 1, [], new WC_Order() ) );
	}

	public function testFinalHoldRunsIndependentlyBeforeLaterCallbacks(): void {
		$this->registerGuard();
		add_action( self::PROCESSED, static function (): never {
			throw new LogicException( 'A later callback ran before the Classic hold.' );
		}, 0, 0 );
		WC()->cart = new WC_Cart( [ true ] );

		$this->assertHeld( static fn () => ClassicCheckoutFixtures::run( self::PROCESSED, 1, [], new WC_Order() ) );
		$this->assertHeld( static fn () => ClassicCheckoutFixtures::run( self::PROCESSED, 1, [], new WC_Order() ) );
	}

	public function testNonlocalFixtureDoesNotRegisterClassicHooks(): void {
		ClassicCheckoutFixtures::$environment = 'production';
		$this->registerGuard();
		self::assertSame( [], ClassicCheckoutFixtures::$actions );
	}

	public static function validationOutcomes(): iterable {
		yield 'valid input' => [ false ];
		yield 'invalid input' => [ true ];
	}

	private function registerGuard(): void {
		( new CheckoutGuard( new CartPricing() ) )->register();
	}

	private function assertHeld( callable $callback ): void {
		try {
			$callback();
		} catch ( RuntimeException $error ) {
			self::assertSame( self::MESSAGE, $error->getMessage() );
			return;
		}
		self::fail( 'Expected the Classic checkout hold.' );
	}
}
