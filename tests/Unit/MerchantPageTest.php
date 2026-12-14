<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use SabbirTechLabs\TradeMatrix\Admin\MerchantPage;
use SabbirTechLabs\TradeMatrix\Application\Security\Roles;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class MerchantPageTest extends TestCase {
	protected function setUp(): void {
		require_once dirname( __DIR__ ) . '/Support/MerchantPageFixtures.php';
	}

	public function testUnscopedManagerReceivesNoMenuOrAssetsAndRenderDeniesAccess(): void {
		MerchantPageFixtures::$caps = [ 'manage_woocommerce', 'read_private_products' ];
		$page = $this->registerPage();
		$page->enqueue( MerchantPageFixtures::HOOK );

		self::assertSame( [], MerchantPageFixtures::$menus );
		self::assertSame( [], MerchantPageFixtures::$styles );
		self::assertSame( [], MerchantPageFixtures::$scripts );
		self::assertSame( [], MerchantPageFixtures::$inline );

		$this->expectException( RuntimeException::class );
		$this->expectExceptionCode( 403 );
		$page->render();
	}

	public function testScopedManagerGetsOnlyAuthorizedConfigurationAndPageAssets(): void {
		MerchantPageFixtures::$caps = [ 'manage_woocommerce', Roles::RULES, 'edit_products', 'read_private_products', 'list_users' ];
		$page = $this->registerPage();
		self::assertCount( 1, MerchantPageFixtures::$menus );
		self::assertSame( 'manage_woocommerce', MerchantPageFixtures::$menus[0][2] );

		$page->enqueue( 'toplevel_page_other-plugin' );
		self::assertSame( [], MerchantPageFixtures::$scripts );

		$page->enqueue( MerchantPageFixtures::HOOK );

		self::assertSame( [ [ 'tradematrix-merchant', 'http://127.0.0.1/wp-content/plugins/tradematrix/build/admin.js', [ 'wp-element', 'wp-api-fetch', 'wp-i18n' ], '1700000000', true ] ], MerchantPageFixtures::$scripts );
		self::assertSame( [ [ 'tradematrix-merchant', 'http://127.0.0.1/wp-content/plugins/tradematrix/build/admin.css', [], '1700000000' ] ], MerchantPageFixtures::$styles );
		self::assertSame( [ [ 'tradematrix-merchant', 'tradematrix' ] ], MerchantPageFixtures::$translations );
		self::assertSame( 'before', MerchantPageFixtures::$inline[0][2] );
		self::assertSame(
			[
				'access' => [ 'rules' => true, 'groups' => false, 'settings' => false ],
				'binding' => [ 'currency' => 'USD', 'decimals' => 2 ],
				'links' => [ 'products' => 'http://127.0.0.1/wp-admin/edit.php?post_type=product' ],
				'lookup' => [ 'products' => true, 'categories' => false, 'users' => false ],
			],
			$this->bootstrap()
		);
	}

	public function testAdministratorWithOnlyGroupAndSettingsScopesGetsNoCatalogLookup(): void {
		MerchantPageFixtures::$admin = true;
		MerchantPageFixtures::$caps = [ 'manage_woocommerce', 'manage_options', Roles::GROUPS, Roles::SETTINGS, 'list_users', 'manage_product_terms', 'read_private_products', 'edit_products' ];
		$page = $this->registerPage();
		$page->enqueue( MerchantPageFixtures::HOOK );
		$bootstrap = $this->bootstrap();

		self::assertSame( [ 'rules' => false, 'groups' => true, 'settings' => true ], $bootstrap['access'] );
		self::assertSame( [ 'products' => false, 'categories' => false, 'users' => true ], $bootstrap['lookup'] );
		self::assertSame( [ 'users' => 'http://127.0.0.1/wp-admin/users.php' ], $bootstrap['links'] );
	}

	public function testMissingBuildRemainsAnAccessibleAdminNoticeWithoutBrokenAssets(): void {
		MerchantPageFixtures::$assets = false;
		MerchantPageFixtures::$caps = [ 'manage_woocommerce', Roles::RULES ];
		$page = $this->registerPage();
		$page->enqueue( MerchantPageFixtures::HOOK );
		self::assertSame( [], MerchantPageFixtures::$scripts );

		ob_start();
		try {
			$page->render();
			self::assertStringContainsString( 'id="tradematrix-admin"', ob_get_contents() );
			self::assertStringContainsString( 'notice-error', ob_get_contents() );
			self::assertStringNotContainsString( 'Loading the merchant workspace', ob_get_contents() );
		} finally {
			ob_end_clean();
		}
	}

	public function testEnqueueRechecksPermissionAfterMenuRegistration(): void {
		MerchantPageFixtures::$caps = [ 'manage_woocommerce', Roles::RULES ];
		$page = $this->registerPage();
		MerchantPageFixtures::$caps = [ 'manage_woocommerce' ];
		$page->enqueue( MerchantPageFixtures::HOOK );
		self::assertCount( 1, MerchantPageFixtures::$menus );
		self::assertSame( [], MerchantPageFixtures::$styles );
		self::assertSame( [], MerchantPageFixtures::$scripts );
		self::assertSame( [], MerchantPageFixtures::$inline );
	}

	private function registerPage(): MerchantPage {
		$page = new MerchantPage( dirname( __DIR__, 2 ) . '/tradematrix.php' );
		$page->register();
		self::assertSame( [ 'admin_menu', 'admin_enqueue_scripts' ], array_keys( MerchantPageFixtures::$hooks ) );
		MerchantPageFixtures::$hooks['admin_menu']();

		return $page;
	}

	private function bootstrap(): array {
		self::assertCount( 1, MerchantPageFixtures::$inline );
		$script = MerchantPageFixtures::$inline[0][1];
		$prefix = 'window.TradeMatrixAdmin = ';
		self::assertStringStartsWith( $prefix, $script );

		return json_decode( substr( $script, strlen( $prefix ), -1 ), true, 512, JSON_THROW_ON_ERROR );
	}
}
