<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use SabbirTechLabs\TradeMatrix\Domain\Checkout\HistoricalPriceAudit;
use SabbirTechLabs\TradeMatrix\Domain\Pricing\PricingContext;
use SabbirTechLabs\TradeMatrix\Domain\Pricing\PricingDecision;
use SabbirTechLabs\TradeMatrix\Domain\Pricing\PricingSnapshot;
use SabbirTechLabs\TradeMatrix\Domain\Pricing\RuleEvaluator;
use SabbirTechLabs\TradeMatrix\Infrastructure\Checkout\OrderAudit;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class HistoricalPriceAuditTest extends TestCase {

	protected function setUp(): void {
		require_once dirname( __DIR__ ) . '/Support/HistoricalOrderFixtures.php';
	}

	#[DataProvider('amounts')]
	public function testSnapshotFreezesExactLineAndAggregateDecision( int $scale, string $base, string $minor, string $effective ): void {
		$audit  = HistoricalPriceAudit::fromDecision( $this->decision( $scale, $base ), 2, true );
		$fields = $audit->fields();

		self::assertSame( $minor, $fields['base_unit_minor'] );
		self::assertSame( $effective, $fields['effective_unit_minor'] );
		self::assertSame( 2, $fields['line_quantity'] );
		self::assertSame( 5, $fields['aggregate_quantity'] );
		self::assertSame( $scale, $fields['precision'] );
		self::assertTrue( $fields['catalog_prices_include_tax'] );
		self::assertSame( 'standard', $fields['group'] );
		self::assertSame( '17', $fields['revision'] );
		self::assertSame( [ 'id' => '1', 'version' => '4', 'label' => 'Volume', 'kind' => 'percent', 'min_quantity' => 5 ], $fields['rule'] );
		self::assertArrayNotHasKey( 'candidates', $fields );
		self::assertSame( $fields, HistoricalPriceAudit::fromStorage( array_reverse( $fields, true ) )->fields() );
	}

	public function testWholesaleNoOpHasNoInventedWinner(): void {
		$fields = HistoricalPriceAudit::fromDecision( $this->decision( rule: false ), 2, false )->fields();
		self::assertSame( 'unchanged', $fields['outcome'] );
		self::assertSame( 'no_matching_rule', $fields['reason'] );
		self::assertSame( $fields['base_unit_minor'], $fields['effective_unit_minor'] );
		self::assertNull( $fields['rule'] );
	}

	public function testRetailDecisionCannotProduceHistoricalWholesaleEvidence(): void {
		$this->expectException( InvalidArgumentException::class );
		HistoricalPriceAudit::fromDecision( $this->decision( group: 'retail' ), 2, false );
	}

	#[DataProvider('invalidEvidence')]
	public function testInvalidStoredEvidenceFailsClosed( string $key, mixed $value ): void {
		$fields         = HistoricalPriceAudit::fromDecision( $this->decision(), 2, false )->fields();
		$fields[ $key ] = $value;
		$this->expectException( InvalidArgumentException::class );
		HistoricalPriceAudit::fromStorage( $fields );
	}

	public function testWriteOncePreservesNativeFieldsAndHistoricalValuesAfterAnEdit(): void {
		[ $order, $item ] = $this->nativeLine();
		$sentinel = (object) [ 'id' => 73, 'key' => 'unrelated', 'value' => 'preserved' ];
		WC_Order_Item_Product::$savedMeta[31] = [ $sentinel ];
		$audit  = HistoricalPriceAudit::fromDecision( $this->decision(), 2, false );
		$writer = new OrderAudit();

		self::assertNull( $writer->read( $order, $item ) );
		$writer->writeOnce( $order, $item, $audit );
		$writer->writeOnce( $order, $item, $audit );
		self::assertSame( 1, WC_Order_Item_Product::$saves );
		self::assertSame( '18.00', WC_Order_Factory::$items[31]->subtotal );
		self::assertSame( '16.00', WC_Order_Factory::$items[31]->total );
		self::assertSame( $item->taxes, WC_Order_Factory::$items[31]->taxes );
		self::assertSame( $sentinel, WC_Order_Item_Product::$savedMeta[31][0] );
		self::assertSame( OrderAudit::META_KEY, WC_Order_Item_Product::$savedMeta[31][1]->key );
		self::assertGreaterThan( 0, WC_Order_Item_Product::$savedMeta[31][1]->id );

		$before = $writer->read( $order, $item );
		self::assertSame( $audit->fields(), $before['pricing']->fields() );
		self::assertSame( [
			'subtotal'     => '18.00',
			'total'        => '16.00',
			'subtotal_tax' => '1.250',
			'total_tax'    => '1.11',
			'taxes'        => [ 'subtotal' => [ 1 => '1.250012' ], 'total' => [ 1 => '1.110010' ] ],
		], $before['native_line'] );

		WC_Order_Factory::$orders[21]->status = 'refunded';
		WC_Order_Factory::$items[31]->total   = '15.00';
		WC_Order_Factory::$items[31]->taxes   = [ 'subtotal' => [], 'total' => [] ];
		$after = $writer->read( $order, $item );
		self::assertSame( $before['pricing']->fields(), $after['pricing']->fields() );
		self::assertSame( $before['native_line'], $after['native_line'] );
		$writer->writeOnce( $order, $item, $audit );
		self::assertSame( 1, WC_Order_Item_Product::$saves );
		self::assertSame( '15.00', WC_Order_Factory::$items[31]->total );
	}

	public function testChangedRevisionCannotOverwriteHistoricalValue(): void {
		[ $order, $item ] = $this->nativeLine();
		$writer = new OrderAudit();
		$writer->writeOnce( $order, $item, HistoricalPriceAudit::fromDecision( $this->decision(), 2, false ) );
		$before = WC_Order_Item_Product::$savedMeta[31];

		try {
			$writer->writeOnce( $order, $item, HistoricalPriceAudit::fromDecision( $this->decision( revision: '18' ), 2, false ) );
			self::fail( 'Expected immutable historical evidence.' );
		} catch ( UnexpectedValueException $error ) {
			self::assertSame( 'Historical pricing evidence is already present.', $error->getMessage() );
		}
		self::assertSame( 1, WC_Order_Item_Product::$saves );
		self::assertSame( $before, WC_Order_Item_Product::$savedMeta[31] );
	}

	#[DataProvider('unsafeOrders')]
	public function testRefusesUnprovenNativeLineAuthority( string $case ): void {
		[ $order, $item ] = $this->nativeLine();
		switch ( $case ) {
			case 'foreign':
				WC_Order_Factory::$items[31] = new WC_Order_Item_Product( 31, 22 );
				break;
			case 'refund':
				WC_Order_Item_Product::$savedMeta[31] = [ (object) [ 'key' => '_refunded_item_id', 'value' => 20 ] ];
				break;
			case 'draft':
				WC_Order_Factory::$orders[21]->status = 'checkout-draft';
				break;
			case 'currency':
				WC_Order_Factory::$orders[21]->currency = 'EUR';
				break;
			case 'catalog tax basis':
				WC_Order_Factory::$orders[21]->includesTax = true;
				break;
			case 'line monetary fields':
				WC_Order_Factory::$items[31]->total = '14.00';
				break;
			case 'line quantity':
				WC_Order_Factory::$items[31]->quantity = 3;
				break;
			case 'tax precision':
				WC_Order_Factory::$items[31]->taxes['total'][1] = '0.0000000000001';
				break;
			case 'tax float':
				WC_Order_Factory::$items[31]->taxes['total'][1] = 1.25;
				break;
			case 'negative subtotal':
				WC_Order_Factory::$items[31]->subtotal = '-1.00';
				break;
		}
		try {
			( new OrderAudit() )->writeOnce( $order, $item, HistoricalPriceAudit::fromDecision( $this->decision(), 2, false ) );
			self::fail( 'Expected the audit writer to refuse the line.' );
		} catch ( InvalidArgumentException | UnexpectedValueException $error ) {
			self::assertSame( 0, WC_Order_Item_Product::$saves );
		}
	}

	public function testSignedTaxAmountsRemainExactAndSortedByRate(): void {
		[ $order, $item ] = $this->nativeLine();
		$taxes = [ 'subtotal' => [ 9 => '1.250012', 2 => '-0.001234' ], 'total' => [ 9 => '1.11', 2 => '-0.000005' ] ];
		$item->taxes = $taxes;
		WC_Order_Factory::$items[31]->taxes = $taxes;
		$writer = new OrderAudit();
		$writer->writeOnce( $order, $item, HistoricalPriceAudit::fromDecision( $this->decision(), 2, false ) );
		self::assertSame( [
			'subtotal' => [ 2 => '-0.001234', 9 => '1.250012' ],
			'total'    => [ 2 => '-0.000005', 9 => '1.11' ],
		], $writer->read( $order, $item )['native_line']['taxes'] );
	}

	public function testRefusesNoncanonicalStoredNativeEvidence(): void {
		[ $order, $item ] = $this->nativeLine();
		$writer = new OrderAudit();
		$writer->writeOnce( $order, $item, HistoricalPriceAudit::fromDecision( $this->decision(), 2, false ) );
		$row = WC_Order_Item_Product::$savedMeta[31][0];
		$stored = json_decode( $row->value, true, 8, JSON_THROW_ON_ERROR );
		$stored['native_line']['subtotal_tax'] = 1.25;
		$row->value = json_encode( $stored, JSON_THROW_ON_ERROR );
		$this->expectExceptionMessage( 'Stored historical pricing evidence is inconsistent.' );
		$writer->read( $order, $item );
	}

	#[DataProvider('nonPersistedIds')]
	public function testRefusesAuditRowsWithoutNativePersistedIds( mixed $id ): void {
		[ $order, $item ] = $this->nativeLine();
		$writer = new OrderAudit();
		$audit  = HistoricalPriceAudit::fromDecision( $this->decision(), 2, false );
		$writer->writeOnce( $order, $item, $audit );
		WC_Order_Item_Product::$savedMeta[31][0]->id = $id;

		$this->expectExceptionMessage( 'Stored historical pricing evidence is inconsistent.' );
		$writer->read( $order, $item );
	}

	public function testVirtualReadbackCannotSatisfyANewWrite(): void {
		[ $order, $item ] = $this->nativeLine();
		WC_Order_Item_Product::$returnVirtualWrite = true;
		$writer = new OrderAudit();
		$audit  = HistoricalPriceAudit::fromDecision( $this->decision(), 2, false );

		try {
			$writer->writeOnce( $order, $item, $audit );
			self::fail( 'Expected the virtual readback to fail.' );
		} catch ( UnexpectedValueException $error ) {
			self::assertSame( 'Stored historical pricing evidence is inconsistent.', $error->getMessage() );
		}
		self::assertSame( [], WC_Order_Item_Product::$savedMeta );
	}

	public static function nonPersistedIds(): iterable {
		yield 'virtual zero' => [ 0 ];
		yield 'missing ID' => [ null ];
		yield 'negative' => [ -1 ];
		yield 'numeric string' => [ '101' ];
		yield 'float' => [ 101.0 ];
		yield 'boolean' => [ true ];
	}

	public function testRefusesAnAlreadyStoredReservedKeyAlias(): void {
		[ $order, $item ] = $this->nativeLine();
		$writer = new OrderAudit();
		$audit  = HistoricalPriceAudit::fromDecision( $this->decision(), 2, false );
		$writer->writeOnce( $order, $item, $audit );
		WC_Order_Item_Product::$savedMeta[31][0]->key = strtoupper( OrderAudit::META_KEY ) . ' ';

		$this->expectExceptionMessage( 'Stored historical pricing evidence is inconsistent.' );
		$writer->writeOnce( $order, $item, $audit );
	}

	public function testRefusesDuplicatePersistedRows(): void {
		[ $order, $item ] = $this->nativeLine();
		$writer = new OrderAudit();
		$audit  = HistoricalPriceAudit::fromDecision( $this->decision(), 2, false );
		$writer->writeOnce( $order, $item, $audit );
		WC_Order_Item_Product::$savedMeta[31][] = clone WC_Order_Item_Product::$savedMeta[31][0];
		$this->expectExceptionMessage( 'Stored historical pricing evidence is inconsistent.' );
		$writer->read( $order, $item );
	}

	public function testRefusesSnapshotCopiedToADifferentOriginalLine(): void {
		[ $order, $item ] = $this->nativeLine();
		$other  = WC_Order_Factory::$items[32] = new WC_Order_Item_Product( 32, 21 );
		$writer = new OrderAudit();
		$writer->writeOnce( $order, $item, HistoricalPriceAudit::fromDecision( $this->decision(), 2, false ) );
		WC_Order_Item_Product::$savedMeta[32] = WC_Order_Item_Product::$savedMeta[31];
		$this->expectExceptionMessage( 'Stored historical pricing evidence is inconsistent.' );
		$writer->read( $order, $other );
	}

	public function testMissingPersistenceCannotSucceed(): void {
		[ $order, $item ] = $this->nativeLine();
		WC_Order_Item_Product::$dropSave = true;
		$this->expectExceptionMessage( 'Historical pricing evidence did not persist as expected.' );
		( new OrderAudit() )->writeOnce( $order, $item, HistoricalPriceAudit::fromDecision( $this->decision(), 2, false ) );
	}

	public static function amounts(): iterable {
		yield 'precision 0' => [ 0, '10', '10', '9' ];
		yield 'precision 2' => [ 2, '10.00', '1000', '900' ];
		yield 'precision 3' => [ 3, '1.005', '1005', '905' ];
	}

	public static function invalidEvidence(): iterable {
		yield 'unknown field' => [ 'extra', true ];
		yield 'noncanonical amount' => [ 'base_unit_minor', '0012' ];
		yield 'precision' => [ 'precision', 1 ];
		yield 'aggregate smaller than line' => [ 'aggregate_quantity', 1 ];
		yield 'untrusted adjustment' => [ 'rule', [ 'id' => '1', 'version' => '4', 'label' => 'Volume', 'kind' => 'other', 'min_quantity' => 5 ] ];
	}

	public static function unsafeOrders(): iterable {
		foreach ( [ 'foreign', 'refund', 'draft', 'currency', 'catalog tax basis', 'line monetary fields', 'line quantity',
			'tax precision', 'tax float', 'negative subtotal' ] as $case ) {
			yield $case => [ $case ];
		}
	}

	private function nativeLine(): array {
		$order = WC_Order_Factory::$orders[21] = new WC_Order( 21 );
		$item  = WC_Order_Factory::$items[31] = new WC_Order_Item_Product( 31, 21 );
		return [ clone $order, clone $item ];
	}

	private function decision( int $scale = 2, string $base = '10.00', bool $rule = true, string $group = 'standard', string $revision = '17' ): PricingDecision {
		$rules = $rule ? [
			[
				'id'      => '1',
				'version' => '4',
				'binding' => null,
				'body'    => [
					'label'      => 'Volume',
					'status'     => 'active',
					'priority'   => 0,
					'groups'     => 'all',
					'target'     => [ 'type' => 'all', 'ids' => [] ],
					'mode'       => 'tiered',
					'allow_zero' => false,
					'tiers'      => [ [ 'min_qty' => 5, 'kind' => 'percent', 'value' => '10' ] ],
				],
			],
		] : [];
		$snapshot = PricingSnapshot::fromStorage( [
			'epoch'           => str_repeat( 'a', 32 ),
			'revision'        => $revision,
			'binding'         => [ 'currency' => 'USD', 'decimals' => $scale ],
			'enabled'         => true,
			'review_required' => false,
			'rules'           => $rules,
		] );
		$context = new PricingContext( 'USD', $scale, $group, '11', '12', [], $base, 5, true, new DateTimeImmutable( '2026-12-01T00:00:00Z' ) );
		return ( new RuleEvaluator() )->evaluate( $context, $snapshot );
	}
}
