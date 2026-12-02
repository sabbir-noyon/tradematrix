<?php

declare(strict_types=1);

namespace SabbirTechLabs\TradeMatrix\Infrastructure\Database;

use mysqli;
use mysqli_result;
use mysqli_sql_exception;
use Throwable;

final class Connection {

	private ?mysqli $handle;
	private readonly int $threadId;
	private bool $inTransaction = false;

	private function __construct( mysqli $handle ) {
		$this->handle   = $handle;
		$this->threadId = $handle->thread_id;
	}

	public static function open(): self {
		global $wpdb;
		if (
			PHP_INT_SIZE !== 8
			|| ! extension_loaded( 'mysqli' )
			|| ! extension_loaded( 'mysqlnd' )
			|| ! $wpdb instanceof \wpdb
			|| get_class( $wpdb ) !== \wpdb::class
			|| ! defined( 'WP_CONTENT_DIR' )
			|| ! defined( 'DB_HOST' )
			|| ! defined( 'DB_NAME' )
			|| ! defined( 'DB_USER' )
			|| ! defined( 'DB_PASSWORD' )
			|| file_exists( WP_CONTENT_DIR . '/db.php' )
			|| is_link( WP_CONTENT_DIR . '/db.php' )
			|| ( defined( 'MYSQL_CLIENT_FLAGS' ) && MYSQL_CLIENT_FLAGS !== 0 )
		) {
			throw new DatabaseException( 'This WordPress database configuration is unsupported.' );
		}

		$address = $wpdb->parse_db_host( DB_HOST );
		if ( ! $address || ! $wpdb->dbh instanceof mysqli ) {
			throw new DatabaseException( 'The WordPress database connection could not be verified.' );
		}

		[$host, $port, $socket, $ipv6] = $address;
		if ( $host === '' || str_starts_with( strtolower( $host ), 'p:' ) ) {
			throw new DatabaseException( 'The WordPress database address is unsupported.' );
		}

		try {
			$source = self::serverIdentity( $wpdb->dbh );
			// phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_init -- Dedicated session prevents wpdb query replay.
			$handle = mysqli_init();
			if ( $handle === false || ! $handle->options( MYSQLI_OPT_CONNECT_TIMEOUT, 5 ) ) {
				throw new DatabaseException( 'The TradeMatrix database connection could not be initialized.' );
			}
			// WordPress disables mysqli's strict reporting. Failed authentication must stay out of page output.
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Report a redacted exception instead of authentication warnings.
			if ( ! @$handle->real_connect( $ipv6 ? '[' . $host . ']' : $host, DB_USER, DB_PASSWORD, DB_NAME, $port, $socket ) ) {
				throw new DatabaseException( 'The TradeMatrix database connection could not be opened.' );
			}

			try {
				if (
					$source !== self::serverIdentity( $handle ) || $handle->thread_id === $wpdb->dbh->thread_id
					|| ! $handle->set_charset( 'utf8mb4' )
				) {
					throw new DatabaseException( 'A distinct matching database session could not be verified.' );
				}

				$connection = new self( $handle );
				$cluster    = $connection->row( "SHOW GLOBAL VARIABLES LIKE 'wsrep_on'" );
				if ( $cluster !== null && strtoupper( (string) $cluster['Value'] ) !== 'OFF' ) {
					throw new DatabaseException( 'Clustered database routing is unsupported.' );
				}
				$connection->execute( "SET SESSION sql_mode = 'STRICT_ALL_TABLES,NO_ENGINE_SUBSTITUTION'" );
				$connection->execute( "SET SESSION time_zone = '+00:00'" );
				$connection->execute( 'SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ' );
				$connection->execute( 'SET SESSION check_constraint_checks = ON, SESSION foreign_key_checks = ON' );
				return $connection;
			} catch ( Throwable $error ) {
				$handle->close();
				throw $error;
			}
		} catch ( mysqli_sql_exception $error ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Only a fixed message and the integer errno are retained.
			throw new DatabaseException( 'The TradeMatrix database connection could not be verified.', $error->getCode() );
		}
	}

	public function execute( string $sql, array $parameters = array() ): int {
		$result = $this->run( $sql, $parameters );
		if ( $result instanceof mysqli_result ) {
			$result->free();
			throw new DatabaseException( 'Expected a database statement without a result set.' );
		}

		return $this->session()->affected_rows;
	}

	public function rows( string $sql, array $parameters = array() ): array {
		$result = $this->run( $sql, $parameters );
		if ( ! $result instanceof mysqli_result ) {
			throw new DatabaseException( 'Expected a database result set.' );
		}

		try {
			return $result->fetch_all( MYSQLI_ASSOC );
		} finally {
			$result->free();
		}
	}

	public function row( string $sql, array $parameters = array() ): ?array {
		return $this->rows( $sql, $parameters )[0] ?? null;
	}

	public function insertId(): string {
		return (string) $this->session()->insert_id;
	}

	public function transaction( callable $work, bool $read_only = false ): mixed {
		if ( $this->inTransaction ) {
			throw new DatabaseException( 'Nested database transactions are unsupported.' );
		}

		$handle = $this->session();
		$state  = $this->row( 'SELECT @@in_transaction AS active_transaction, @@autocommit AS autocommit' );
		if ( (string) ( $state['active_transaction'] ?? '1' ) !== '0' || (string) ( $state['autocommit'] ?? '0' ) !== '1' ) {
			throw new DatabaseException( 'The database session already owns a transaction.' );
		}

		$flags = $read_only ? MYSQLI_TRANS_START_READ_ONLY | MYSQLI_TRANS_START_WITH_CONSISTENT_SNAPSHOT : 0;
		try {
			if ( ! $handle->begin_transaction( $flags ) ) {
				throw new DatabaseException( 'The database transaction could not start.' );
			}
		} catch ( mysqli_sql_exception $error ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Only a fixed message and the integer errno are retained.
			throw new DatabaseException( 'The database transaction could not start.', $error->getCode() );
		}

		$this->inTransaction = true;
		try {
			$result = $work( $this );
			$this->session();
		} catch ( Throwable $error ) {
			try {
				if ( ! $handle->rollback() ) {
					$this->close();
				}
			} catch ( Throwable ) {
				$this->close();
			}
			throw $error;
		} finally {
			$this->inTransaction = false;
		}

		try {
			if ( ! $handle->commit() ) {
				throw new DatabaseException( 'Database commit could not be confirmed.' );
			}
		} catch ( Throwable ) {
			$this->close();
			if ( $read_only ) {
				throw new DatabaseException( 'The consistent database read could not be completed.' );
			}
			throw new AmbiguousCommit( 'The database commit outcome could not be confirmed.' );
		}

		return $result;
	}

	public function advisoryLock( string $name, callable $work ): mixed {
		if ( $this->inTransaction || $name === '' || strlen( $name ) > 64 ) {
			throw new DatabaseException( 'Invalid database advisory lock request.' );
		}
		$lock = $this->row( 'SELECT GET_LOCK(?, 0) AS acquired', array( $name ) );
		if ( (string) ( $lock['acquired'] ?? '0' ) !== '1' ) {
			throw new DatabaseException( 'Another database operation holds the requested lock.' );
		}

		try {
			return $work( $this );
		} finally {
			try {
				$released = $this->row( 'SELECT RELEASE_LOCK(?) AS released', array( $name ) );
				if ( (string) ( $released['released'] ?? '0' ) !== '1' ) {
					$this->close();
				}
			} catch ( Throwable ) {
				$this->close();
			}
		}
	}

	public function ownsLock( string $name ): bool {
		$lock = $this->row( 'SELECT IS_USED_LOCK(?) AS owner', array( $name ) );

		return (string) ( $lock['owner'] ?? '' ) === (string) $this->threadId;
	}

	public function close(): void {
		if ( $this->handle !== null ) {
			$handle       = $this->handle;
			$this->handle = null;
			$handle->close();
		}
	}

	private static function serverIdentity( mysqli $handle ): array {
		$result = $handle->query(
			'SELECT DATABASE() AS schema_name, @@hostname AS host_name, @@port AS listen_port,'
				. ' @@server_id AS server_id, @@datadir AS data_directory, @@version AS server_version,'
				. ' @@read_only AS read_only, @@in_transaction AS active_transaction, @@autocommit AS autocommit'
		);
		if ( ! $result instanceof mysqli_result ) {
			throw new DatabaseException( 'The database server identity could not be verified.' );
		}
		$identity = $result->fetch_assoc();
		$result->free();

		if (
			! is_array( $identity ) || $identity['schema_name'] !== DB_NAME
			|| ! preg_match( '/^(\d+\.\d+\.\d+)-MariaDB/i', (string) $identity['server_version'], $version )
			|| version_compare( $version[1], '10.11.0', '<' )
			|| (string) $identity['read_only'] !== '0' || (string) $identity['active_transaction'] !== '0'
			|| (string) $identity['autocommit'] !== '1'
		) {
			throw new DatabaseException( 'The database requires a writable MariaDB 10.11 or later primary session.' );
		}

		return array_map( 'strval', $identity );
	}

	private function session(): mysqli {
		if ( $this->handle === null || $this->handle->thread_id !== $this->threadId ) {
			throw new DatabaseException( 'The pinned database session is no longer available.' );
		}

		return $this->handle;
	}

	private function run( string $sql, array $parameters ): mysqli_result|true {
		if ( $this->inTransaction && ! preg_match( '/\A\s*(?:SELECT|INSERT|UPDATE|DELETE)\b/i', $sql ) ) {
			throw new DatabaseException( 'The statement cannot run in a TradeMatrix business transaction.' );
		}

		try {
			$handle = $this->session();
			$result = $parameters === array() ? $handle->query( $sql ) : $handle->execute_query( $sql, $parameters );
			if ( $result === false ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Only a fixed message and the integer errno are retained.
				throw new DatabaseException( 'The database statement failed.', $handle->errno );
			}
			return $result;
		} catch ( mysqli_sql_exception $error ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Only a fixed message and the integer errno are retained.
			throw new DatabaseException( 'The database statement failed.', $error->getCode() );
		}
	}
}
