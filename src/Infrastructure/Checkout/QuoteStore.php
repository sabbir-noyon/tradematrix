<?php
/**
 * Reviewed checkout persistence on the verified primary.
 *
 * @package TradeMatrix
 */

declare(strict_types=1);

namespace SabbirTechLabs\TradeMatrix\Infrastructure\Checkout;

use InvalidArgumentException;
use UnexpectedValueException;
use SabbirTechLabs\TradeMatrix\Domain\Checkout\AttemptOutcome;
use SabbirTechLabs\TradeMatrix\Domain\Checkout\QuoteReference;
use SabbirTechLabs\TradeMatrix\Domain\RuleDefinition;
use SabbirTechLabs\TradeMatrix\Infrastructure\Database\Connection;
use SabbirTechLabs\TradeMatrix\Infrastructure\Database\Schema;
use SabbirTechLabs\TradeMatrix\Infrastructure\Database\Tables;
use SabbirTechLabs\TradeMatrix\Infrastructure\Groups\Journal;
use SabbirTechLabs\TradeMatrix\Infrastructure\Rules\RuleStore;
use SabbirTechLabs\TradeMatrix\Infrastructure\Rules\WooBinding;

final class QuoteStore {

	private readonly string $owners;
	private readonly string $quotes;

	public function __construct( private readonly Connection $db, private readonly Tables $tables ) {
		$this->owners = $tables->name( 'checkout_owner' );
		$this->quotes = $tables->name( 'checkout_quote' );
	}

	public function issue( string $owner, string $epoch, string $channel, string $revision, string $cart, string $material, array $shopper ): QuoteReference {
		self::validate( $channel, $cart, $material );
		$quote = QuoteReference::issue();
		$this->withAuthority(
			$owner,
			$epoch,
			$revision,
			$shopper,
			function () use ( $owner, $epoch, $channel, $revision, $cart, $material, $quote, $shopper ): void {
				$this->db->execute( "INSERT INTO {$this->owners} (owner_digest) VALUES (?) ON DUPLICATE KEY UPDATE owner_digest = owner_digest", [ $owner ] );
				$this->requireOwner( $owner, null );
				$this->db->execute(
					"DELETE FROM {$this->quotes} WHERE owner_digest = ? AND channel = ? AND state = 'presented'
					AND fence IS NULL AND expires_at <= UNIX_TIMESTAMP() ORDER BY expires_at, quote_digest LIMIT 25",
					[ $owner, $channel ]
				);
				$count = $this->db->row(
					"SELECT COUNT(*) AS live FROM {$this->quotes} WHERE owner_digest = ? AND epoch = ? AND channel = ? AND state = 'presented' AND expires_at > UNIX_TIMESTAMP()",
					[ $owner, $epoch, $channel ]
				);
				if ( null === $count ) {
					throw new UnexpectedValueException( 'The reviewed quote count is unavailable.' );
				}
				if ( (int) $count['live'] >= 5 ) {
					throw new QuoteCapacityExhausted( 'The reviewed quote limit was reached.' );
				}
				$this->changed( $this->db->execute(
					"INSERT INTO {$this->quotes} (quote_digest, owner_digest, epoch, channel, revision, cart_digest, material_digest, shopper_id, shopper_revision, shopper_roles_digest, expires_at, state)
					VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, UNHEX(?), UNIX_TIMESTAMP() + 900, 'presented')",
					[ $quote->digest(), $owner, $epoch, $channel, $revision, $cart, $material, $shopper['actor'], $shopper['subject'], $shopper['roles'] ]
				) );
			}
		);
		return $quote;
	}

	/** Check a client-held reference without renewing its lifetime or consuming it. */
	public function reuse( QuoteReference $quote, string $owner, string $epoch, string $channel, string $revision, string $cart, string $material, array $shopper ): bool {
		self::validate( $channel, $cart, $material );
		return $this->withAuthority(
			$owner,
			$epoch,
			$revision,
			$shopper,
			function () use ( $quote, $owner, $epoch, $channel, $revision, $cart, $material, $shopper ): bool {
				$ownerRow = $this->db->row( "SELECT active_fence FROM {$this->owners} WHERE owner_digest = ? FOR UPDATE", [ $owner ] );
				if ( null === $ownerRow || null !== $ownerRow['active_fence'] ) {
					return false;
				}
				return null !== $this->db->row(
					"SELECT 1 FROM {$this->quotes}
					WHERE quote_digest = ? AND owner_digest = ? AND epoch = ? AND channel = ? AND revision = ?
					AND cart_digest = ? AND material_digest = ? AND shopper_id = ? AND shopper_revision = ?
					AND shopper_roles_digest = UNHEX(?) AND state = 'presented' AND fence IS NULL
					AND expires_at > UNIX_TIMESTAMP() FOR UPDATE",
					[ $quote->digest(), $owner, $epoch, $channel, $revision, $cart, $material, $shopper['actor'], $shopper['subject'], $shopper['roles'] ]
				);
			}
		);
	}

	public function claim( QuoteReference $quote, string $owner, string $epoch, string $channel, string $revision, string $cart, string $material, array $shopper ): string {
		self::validate( $channel, $cart, $material );
		$fence = random_bytes( 32 );
		$this->withAuthority(
			$owner,
			$epoch,
			$revision,
			$shopper,
			function () use ( $quote, $owner, $epoch, $channel, $revision, $cart, $material, $fence, $shopper ): void {
				$this->requireOwner( $owner, null );
				$this->changed( $this->db->execute(
					"UPDATE {$this->quotes} SET state = 'claimed', fence = ?, claim_revision = ?
					WHERE quote_digest = ? AND owner_digest = ? AND epoch = ? AND channel = ? AND cart_digest = ? AND material_digest = ?
					AND shopper_id = ? AND shopper_revision = ? AND shopper_roles_digest = UNHEX(?)
					AND state = 'presented' AND fence IS NULL AND expires_at > UNIX_TIMESTAMP()",
					[ $fence, $revision, $quote->digest(), $owner, $epoch, $channel, $cart, $material, $shopper['actor'], $shopper['subject'], $shopper['roles'] ]
				) );
				$this->changed( $this->db->execute(
					"UPDATE {$this->owners} SET active_fence = ? WHERE owner_digest = ? AND active_fence IS NULL",
					[ $fence, $owner ]
				) );
			}
		);
		return $fence;
	}

	public function bindOrder( QuoteReference $quote, string $owner, string $epoch, string $revision, string $fence, string $orderId, array $shopper ): void {
		$this->advance( $quote, $owner, $epoch, $revision, $fence, $orderId, $shopper, false );
	}

	public function markPaymentMayHaveStarted( QuoteReference $quote, string $owner, string $epoch, string $revision, string $fence, string $orderId, array $shopper ): void {
		$this->advance( $quote, $owner, $epoch, $revision, $fence, $orderId, $shopper, true );
	}

	/** Record the first execution intent before allowing a gateway or native zero completion. */
	public function beginRun( QuoteReference $quote, string $owner, string $epoch, string $revision, string $fence, string $orderId, array $shopper, string $minor, ?string $gateway ): string {
		if ( ! preg_match( '/\A(?:0|[1-9][0-9]{0,18})\z/', $minor ) || (string) (int) $minor !== $minor
			|| ( '0' === $minor ? null !== $gateway : 'tmx_phase3c_probe' !== $gateway ) ) {
			throw new InvalidArgumentException( 'Invalid checkout execution boundary.' );
		}
		$run = random_bytes( 32 );
		$this->advance(
			$quote,
			$owner,
			$epoch,
			$revision,
			$fence,
			$orderId,
			$shopper,
			true,
			function () use ( $fence, $run, $orderId, $shopper, $minor, $gateway ): void {
				$table   = $this->tables->name( 'checkout_run' );
				$binding = $shopper['binding'];
				$this->changed( $this->db->execute(
					"INSERT INTO {$table} (fence, run_number, run_id, order_id, branch, gateway, currency, price_decimals, amount_minor, state, created_at)
					VALUES (?, 1, ?, ?, ?, ?, ?, ?, ?, 'intent', UTC_TIMESTAMP(6))",
					[ $fence, $run, $orderId, '0' === $minor ? 'zero' : 'paid', $gateway, $binding['currency'], $binding['decimals'], $minor ]
				) );
			}
		);
		return $run;
	}

	/** Reconcile an exact invocation against independently verified native or gateway evidence. */
	public function reconcileRun( string $owner, string $epoch, string $fence, string $orderId, string $run, string $outcome, ?string $evidence ): void {
		RuleDefinition::positiveId( $orderId );
		if ( 32 !== strlen( $owner ) || 16 !== strlen( $epoch ) || 32 !== strlen( $fence ) || 32 !== strlen( $run )
			|| ! in_array( $outcome, [ 'unknown', 'confirmed', 'not_executed', 'declined' ], true )
			|| ( 'unknown' === $outcome ? null !== $evidence : null === $evidence || 32 !== strlen( $evidence ) ) ) {
			throw new InvalidArgumentException( 'Invalid checkout execution evidence.' );
		}
		( new Schema( $this->db, $this->tables ) )->assertReady();
		$this->db->transaction(
			function () use ( $owner, $epoch, $fence, $orderId, $run, $outcome, $evidence ): void {
				( new RuleStore( $this->db, $this->tables ) )->config( true );
				$this->requireOwner( $owner, $fence );
				$quote = $this->db->row(
					"SELECT 1 FROM {$this->quotes} WHERE owner_digest = ? AND epoch = ? AND fence = ? AND order_id = ?
					AND state = 'payment_may_have_started' FOR UPDATE",
					[ $owner, $epoch, $fence, $orderId ]
				);
				$table = $this->tables->name( 'checkout_run' );
				$row = $this->db->row(
					"SELECT state, branch, evidence_digest FROM {$table} WHERE fence = ? AND order_id = ? AND run_id = ? FOR UPDATE",
					[ $fence, $orderId, $run ]
				);
				if ( null === $quote || null === $row || ( 'declined' === $outcome && 'paid' !== $row['branch'] ) ) {
					throw new UnexpectedValueException( 'Checkout execution evidence does not match the attempt.' );
				}
				if ( $outcome === $row['state'] && $evidence === $row['evidence_digest'] ) {
					return;
				}
				if ( ! in_array( $row['state'], [ 'intent', 'unknown' ], true ) ) {
					throw new UnexpectedValueException( 'Checkout execution already has a different terminal outcome.' );
				}
				$this->changed( $this->db->execute(
					"UPDATE {$table} SET state = ?, evidence_digest = ?, resolved_at = IF(? IS NULL, NULL, UTC_TIMESTAMP(6))
					WHERE fence = ? AND run_id = ?",
					[ $outcome, $evidence, $evidence, $fence, $run ]
				) );
			}
		);
	}

	/** Reserve execution for the same order after a verified no-charge result. */
	public function retryRun( string $owner, string $epoch, string $revision, string $fence, string $orderId, string $previousRun, array $shopper, string $minor ): string {
		RuleDefinition::positiveId( $orderId );
		if ( 32 !== strlen( $fence ) || 32 !== strlen( $previousRun )
			|| ! preg_match( '/\A[1-9][0-9]{0,18}\z/', $minor ) || (string) (int) $minor !== $minor ) {
			throw new InvalidArgumentException( 'Invalid checkout retry boundary.' );
		}
		$next = random_bytes( 32 );
		$this->withAuthority(
			$owner,
			$epoch,
			$revision,
			$shopper,
			function () use ( $owner, $epoch, $fence, $orderId, $previousRun, $shopper, $minor, $next ): void {
				$this->requireOwner( $owner, $fence );
				$quote = $this->db->row(
					"SELECT shopper_id, shopper_revision, HEX(shopper_roles_digest) AS roles
					FROM {$this->quotes} WHERE owner_digest = ? AND epoch = ? AND fence = ? AND order_id = ?
					AND state = 'payment_may_have_started' FOR UPDATE",
					[ $owner, $epoch, $fence, $orderId ]
				);
				$table = $this->tables->name( 'checkout_run' );
				$prior = $this->db->row( "SELECT * FROM {$table} WHERE fence = ? ORDER BY run_number DESC LIMIT 1 FOR UPDATE", [ $fence ] );
				$binding = $shopper['binding'];
				if ( null === $quote || $shopper['actor'] !== (int) $quote['shopper_id']
					|| $shopper['subject'] !== (string) $quote['shopper_revision'] || ! hash_equals( $shopper['roles'], strtolower( $quote['roles'] ) )
					|| null === $prior || ! hash_equals( $previousRun, $prior['run_id'] )
					|| (string) $prior['order_id'] !== $orderId || 'paid' !== $prior['branch'] || 'tmx_phase3c_probe' !== $prior['gateway']
					|| ! in_array( $prior['state'], [ 'declined', 'not_executed' ], true ) || null === $prior['evidence_digest']
					|| (string) $prior['amount_minor'] !== $minor || $prior['currency'] !== $binding['currency']
					|| (int) $prior['price_decimals'] !== $binding['decimals'] || (int) $prior['run_number'] >= 4294967295 ) {
					throw new UnexpectedValueException( 'Checkout retry has no definitive prior no-charge outcome.' );
				}
				$this->changed( $this->db->execute(
					"INSERT INTO {$table} (fence, run_number, run_id, order_id, branch, gateway, currency, price_decimals, amount_minor, state, created_at)
					VALUES (?, ?, ?, ?, 'paid', ?, ?, ?, ?, 'intent', UTC_TIMESTAMP(6))",
					[ $fence, 1 + (int) $prior['run_number'], $next, $orderId, $prior['gateway'], $binding['currency'], $binding['decimals'], $minor ]
				) );
			}
		);
		return $next;
	}

	/** Consume the zero-only permit before invoking native completion. */
	public function consumeZeroRun( string $owner, string $epoch, string $revision, string $fence, string $orderId, string $run, array $shopper ): void {
		$this->checkZeroRun( $owner, $epoch, $revision, $fence, $orderId, $run, $shopper, true );
	}

	public function assertConsumedZeroRun( string $owner, string $epoch, string $revision, string $fence, string $orderId, string $run, array $shopper ): void {
		$this->checkZeroRun( $owner, $epoch, $revision, $fence, $orderId, $run, $shopper, false );
	}

	private function checkZeroRun( string $owner, string $epoch, string $revision, string $fence, string $orderId, string $run, array $shopper, bool $consume ): void {
		RuleDefinition::positiveId( $orderId );
		if ( 32 !== strlen( $fence ) || 32 !== strlen( $run ) ) {
			throw new InvalidArgumentException( 'Invalid zero-payable checkout authority.' );
		}
		$this->withAuthority(
			$owner,
			$epoch,
			$revision,
			$shopper,
			function () use ( $owner, $epoch, $revision, $fence, $orderId, $run, $shopper, $consume ): void {
				$this->requireOwner( $owner, $fence );
				$quote = $this->db->row(
					"SELECT 1 FROM {$this->quotes} WHERE owner_digest = ? AND epoch = ? AND fence = ? AND order_id = ?
					AND claim_revision = ? AND state = 'payment_may_have_started' FOR UPDATE",
					[ $owner, $epoch, $fence, $orderId, $revision ]
				);
				if ( null === $quote ) {
					throw new UnexpectedValueException( 'Zero-payable checkout authority is missing.' );
				}
				$table   = $this->tables->name( 'checkout_run' );
				$binding = $shopper['binding'];
				$where   = " WHERE fence = ? AND order_id = ? AND run_id = ?
					AND branch = 'zero' AND amount_minor = 0 AND gateway IS NULL AND state = ?
					AND currency = ? AND price_decimals = ?";
				$params  = [ $fence, $orderId, $run, $consume ? 'intent' : 'unknown', $binding['currency'], $binding['decimals'] ];
				if ( $consume ) {
					$this->changed( $this->db->execute( "UPDATE {$table} SET state = 'unknown'" . $where, $params ) );
				} elseif ( null === $this->db->row( "SELECT 1 FROM {$table}" . $where . ' FOR UPDATE', $params ) ) {
					throw new UnexpectedValueException( 'Zero-payable checkout authority is missing.' );
				}
			}
		);
	}

	public function assertUnboundClaim( QuoteReference $quote, string $owner, string $epoch, string $revision, string $fence, array $shopper ): void {
		if ( 32 !== strlen( $fence ) ) {
			throw new InvalidArgumentException( 'Invalid checkout authority.' );
		}
		$this->withAuthority(
			$owner,
			$epoch,
			$revision,
			$shopper,
			function () use ( $quote, $owner, $epoch, $revision, $fence ): void {
				$this->requireOwner( $owner, $fence );
				$row = $this->db->row(
					"SELECT 1 FROM {$this->quotes} WHERE quote_digest = ? AND owner_digest = ? AND epoch = ? AND claim_revision = ?
					AND fence = ? AND state = 'claimed' AND order_id IS NULL FOR UPDATE",
					[ $quote->digest(), $owner, $epoch, $revision, $fence ]
				);
				if ( null === $row ) {
					throw new UnexpectedValueException( 'The checkout claim is no longer current.' );
				}
			}
		);
	}

	/**
	 * Release an attempt only after independently proving its writer is drained
	 * and no native order or payment exists. Retain the consumed quote and fence.
	 *
	 * @param QuoteReference $quote Original consumed quote.
	 * @param string         $owner Stable owner digest.
	 * @param string         $fence Exact attempt fence.
	 * @param AttemptOutcome $outcome Independently reconciled outcome.
	 * @param bool           $writerDrained Verified writer drainage.
	 */
	public function releaseBeforeOrder( QuoteReference $quote, string $owner, string $fence, AttemptOutcome $outcome, bool $writerDrained ): void {
		if ( 32 !== strlen( $owner ) || 32 !== strlen( $fence ) || ! $outcome->permitsNewClaim( $writerDrained, false, false ) ) {
			throw new UnexpectedValueException( 'Checkout attempt cannot be released.' );
		}
		( new Schema( $this->db, $this->tables ) )->assertReady();
		$this->db->transaction(
			function () use ( $quote, $owner, $fence ): void {
				( new RuleStore( $this->db, $this->tables ) )->config( true );
				$this->requireOwner( $owner, $fence );
				$row = $this->db->row(
					"SELECT state FROM {$this->quotes} WHERE quote_digest = ? AND owner_digest = ? AND fence = ?
					AND state = 'claimed' AND order_id IS NULL FOR UPDATE",
					[ $quote->digest(), $owner, $fence ]
				);
				if ( null === $row ) {
					throw new UnexpectedValueException( 'Checkout attempt cannot be released.' );
				}
				$this->changed( $this->db->execute(
					"UPDATE {$this->owners} SET active_fence = NULL WHERE owner_digest = ? AND active_fence = ?",
					[ $owner, $fence ]
				) );
			}
		);
	}

	private function advance( QuoteReference $quote, string $owner, string $epoch, string $revision, string $fence, string $orderId, array $shopper, bool $payment, ?callable $record = null ): void {
		if ( 32 !== strlen( $fence ) ) {
			throw new InvalidArgumentException( 'Invalid checkout authority.' );
		}
		RuleDefinition::positiveId( $orderId );
		$this->withAuthority(
			$owner,
			$epoch,
			$revision,
			$shopper,
			function () use ( $quote, $owner, $epoch, $revision, $fence, $orderId, $payment, $shopper, $record ): void {
				$this->requireOwner( $owner, $fence );
				$sql = $payment
					? "UPDATE {$this->quotes} SET state = 'payment_may_have_started' WHERE order_id = ? AND state = 'order_bound'"
					: "UPDATE {$this->quotes} SET order_id = ?, state = 'order_bound' WHERE order_id IS NULL AND state = 'claimed'";
				$this->changed( $this->db->execute(
					$sql . ' AND quote_digest = ? AND owner_digest = ? AND epoch = ? AND fence = ? AND claim_revision = ? AND shopper_id = ? AND shopper_revision = ? AND shopper_roles_digest = UNHEX(?)',
					[ $orderId, $quote->digest(), $owner, $epoch, $fence, $revision, $shopper['actor'], $shopper['subject'], $shopper['roles'] ]
				) );
				if ( null !== $record ) {
					$record();
				}
			}
		);
	}

	private function withAuthority( string $owner, string $epoch, string $revision, array $shopper, callable $work ): mixed {
		if ( 32 !== strlen( $owner ) || 16 !== strlen( $epoch )
			|| ! is_int( $shopper['actor'] ?? null ) || $shopper['actor'] <= 0
			|| ! in_array( $shopper['group'] ?? null, [ 'standard', 'vip' ], true )
			|| ! is_string( $shopper['roles'] ?? null ) || ! preg_match( '/\A[a-f0-9]{64}\z/', $shopper['roles'] )
			|| ! is_array( $shopper['binding'] ?? null )
			|| ( $shopper['epoch'] ?? null ) !== bin2hex( $epoch ) || ( $shopper['revision'] ?? null ) !== $revision ) {
			throw new InvalidArgumentException( 'Invalid checkout authority.' );
		}
		RuleDefinition::positiveId( $revision );
		RuleDefinition::positiveId( $shopper['subject'] ?? null );
		( new Schema( $this->db, $this->tables ) )->assertReady();
		return $this->db->transaction(
			function () use ( $epoch, $revision, $shopper, $work ): mixed {
				$store  = new RuleStore( $this->db, $this->tables );
				$config = $store->config( true );
				if ( ! hash_equals( $config['cache_epoch'], $epoch ) || $revision !== (string) $config['pricing_revision']
					|| 1 !== (int) $config['enabled'] || 0 !== (int) $config['review_required'] || null !== $config['binding_pending_token'] ) {
					throw new UnexpectedValueException( 'Checkout authority changed.' );
				}
				$binding = WooBinding::stored( $config );
				if ( $binding !== $shopper['binding'] || $binding !== WooBinding::verified( $store, $binding ) ) {
					throw new UnexpectedValueException( 'Checkout monetary authority changed.' );
				}
				$this->requireShopper( $shopper );
				return $work();
			}
		);
	}

	private function requireShopper( array $shopper ): void {
		$subject = ( new Journal( $this->db, $this->tables ) )->subject( $shopper['actor'], true );
		$meta    = $this->tables->siteName( 'usermeta' );
		$rows    = $this->db->rows(
			"SELECT meta_value FROM {$meta} WHERE user_id = ? AND meta_key = ? LIMIT 2 FOR UPDATE",
			[ $shopper['actor'], $this->tables->sitePrefix() . 'capabilities' ]
		);
		if ( null !== $subject['operation'] || (string) $subject['revision'] !== $shopper['subject']
			|| 1 !== count( $rows ) || ! is_string( $rows[0]['meta_value'] )
			|| ! hash_equals( $shopper['roles'], hash( 'sha256', $rows[0]['meta_value'] ) ) ) {
			throw new UnexpectedValueException( 'Checkout membership authority changed.' );
		}
	}

	private function requireOwner( string $owner, ?string $fence ): void {
		$row = $this->db->row( "SELECT active_fence FROM {$this->owners} WHERE owner_digest = ? FOR UPDATE", [ $owner ] );
		if ( null === $row || $row['active_fence'] !== $fence ) {
			throw new UnexpectedValueException( 'Checkout attempt cannot be authorized.' );
		}
	}

	private function changed( int $rows ): void {
		if ( 1 !== $rows ) {
			throw new UnexpectedValueException( 'Checkout attempt cannot be authorized.' );
		}
	}

	private static function validate( string $channel, string $cart, string $material ): void {
		if ( 32 !== strlen( $cart ) || 32 !== strlen( $material ) || ! in_array( $channel, [ 'classic', 'blocks' ], true ) ) {
			throw new InvalidArgumentException( 'Invalid checkout authority.' );
		}
	}
}
