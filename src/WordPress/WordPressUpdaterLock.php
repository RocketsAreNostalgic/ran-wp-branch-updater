<?php

declare(strict_types=1);

namespace RAN\WPBranchUpdater\V1\WordPress;

use RAN\WPBranchUpdater\V1\Runtime\BranchFailure;
use RAN\WPBranchUpdater\V1\Runtime\FailureReason;
use RuntimeException;
use Throwable;

/**
 * Exact-token auto_updater.lock adapter, including stale-token and option-cache behavior.
 *
 * WordPress Core's WP_Upgrader::create_lock() reclaims expired rows through
 * release_lock(), which calls delete_option() by name. Exact-token releases protect
 * adapter callers from each other's stale reads.
 */
class WordPressUpdaterLock {
	private const NAME             = 'auto_updater.lock';
	private const TIMEOUT          = 3600;
	private const ACQUIRE_ATTEMPTS = 3;

	private ?FailureReason $contention_reason = null;

	/**
	 * Execute one callback while holding the exact auto_updater.lock token.
	 *
	 * Preserves storage failures (LOCK_STORAGE) rather than collapsing them to
	 * release failures (LOCK_RELEASE), keeping any operation failure as cause.
	 *
	 * @template T
	 * @param callable(): T $operation
	 * @return T
	 * @throws BranchFailure When the lock is held/invalid, or lock storage/release is ambiguous.
	 */
	public function run( callable $operation ): mixed {
		$token             = $this->acquire();
		$operation_failure = null;
		try {
			return $operation();
		} catch ( Throwable $failure ) {
			$operation_failure = $failure;
			throw $failure;
		} finally {
			try {
				$released = $this->release( $token );
			} catch ( BranchFailure $failure ) {
				if ( $failure->ambiguous && FailureReason::LOCK_STORAGE === $failure->reason ) {
					if ( null === $operation_failure ) {
						throw $failure;
					}
					self::fail_storage( $failure->getMessage(), $operation_failure );
				}
				self::fail_release( 'WordPress updater lock release failed.', $operation_failure ?? $failure );
			} catch ( Throwable $failure ) {
				self::fail_release( 'WordPress updater lock release failed.', $operation_failure ?? $failure );
			}
			if ( ! $released ) {
				self::fail_release( 'WordPress updater lock could not be released.', $operation_failure );
			}
		}
	}

	/**
	 * Return the active lock token when valid and unexpired, or null otherwise.
	 *
	 * @throws BranchFailure When reading lock storage fails (LOCK_STORAGE, ambiguous).
	 */
	public function current_token(): ?string {
		$stored = $this->read_lock_value();
		return self::is_live_token( $stored ) ? $stored : null;
	}

	/**
	 * Acquire an exact lock token, reclaiming only valid expired tokens.
	 *
	 * @throws RuntimeException When the lock is held, malformed, or expired-lock takeover fails.
	 * @throws BranchFailure    When database access fails (LOCK_STORAGE, ambiguous).
	 */
	public function acquire(): string {
		$this->contention_reason = FailureReason::LOCK_HELD;
		$token                   = self::new_token();
		$stale_failure           = null;
		for ( $attempt = 0; $attempt < self::ACQUIRE_ATTEMPTS; ++$attempt ) {
			if ( $this->insert( $token ) ) {
				return $token;
			}
			$row = $this->read_row();
			if ( null === $row ) {
				$stale_failure = null;
				continue;
			}
			$stored = $this->assert_reclaimable_token( $row->option_value ?? null );
			if ( ! $this->release( $stored ) ) {
				$stale_failure = FailureReason::LOCK_STALE_RELEASE_FAIL;
				continue;
			}
			if ( $this->insert( $token ) ) {
				return $token;
			}
			$stale_failure = FailureReason::LOCK_STALE_REINSERT_FAIL;
		}
		if ( null !== $stale_failure ) {
			$row = $this->read_row();
			if ( null !== $row ) {
				$this->assert_reclaimable_token( $row->option_value ?? null );
				$this->contention_reason = $stale_failure;
			} elseif ( FailureReason::LOCK_STALE_REINSERT_FAIL === $stale_failure ) {
				$this->contention_reason = $stale_failure;
			}
		}
		throw $this->contention_failure();
	}

	/**
	 * Release the lock row only when its exact stored token matches.
	 *
	 * @throws BranchFailure When database access fails (LOCK_STORAGE, ambiguous).
	 */
	public function release( string $token ): bool {
		global $wpdb;
		$result = $this->run_database_query(
			static fn (): int|false => $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name = %s AND CAST(option_value AS BINARY) = %s', $wpdb->options, self::NAME, $token ) )
		);
		return $this->changed_row( $result );
	}

	/** Parse a lock token's integer timestamp without float coercion or overflow. */
	public static function token_timestamp( mixed $token ): ?int {
		if ( ! is_string( $token ) || 1 !== preg_match( '/\A([1-9][0-9]{0,18})(?:\.[0-9]{27})?\z/D', $token, $matches ) ) {
			return null;
		}
		$timestamp = filter_var( $matches[1], FILTER_VALIDATE_INT );
		return is_int( $timestamp ) ? $timestamp : null;
	}

	/** Return true when $token is a well-formed, unexpired lock token. */
	public static function is_live_token( mixed $token, ?int $now = null ): bool {
		$timestamp = self::token_timestamp( $token );
		return null !== $timestamp && $timestamp > ( $now ?? time() ) - self::TIMEOUT;
	}

	/**
	 * Read the raw stored auto_updater.lock option_value directly from $wpdb, or null when absent.
	 *
	 * @throws BranchFailure When reading lock storage fails (LOCK_STORAGE, ambiguous).
	 */
	protected function read_lock_value(): ?string {
		$row    = $this->read_row();
		$stored = $row->option_value ?? null;
		return is_string( $stored ) ? $stored : null;
	}

	/** Core retains its established diagnostic without retaining the algorithm. */
	protected function contention_failure(): RuntimeException {
		return new BranchFailure( 'WordPress updater is already running.', $this->contention_reason ?? FailureReason::LOCK_HELD );
	}

	private function assert_reclaimable_token( mixed $stored ): string {
		if ( ! is_string( $stored ) || null === self::token_timestamp( $stored ) ) {
			$this->contention_reason = FailureReason::LOCK_TOKEN_INVALID;
			throw $this->contention_failure();
		}
		if ( self::is_live_token( $stored ) ) {
			$this->contention_reason = FailureReason::LOCK_HELD;
			throw $this->contention_failure();
		}
		return $stored;
	}

	/** @phpstan-impure */
	private function insert( string $token ): bool {
		global $wpdb;
		$result = $this->run_database_query(
			static fn (): int|false => $wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO %i (option_name, option_value, autoload) VALUES (%s, %s, %s)', $wpdb->options, self::NAME, $token, 'off' ) )
		);
		return $this->changed_row( $result );
	}

	private function changed_row( int|false $result ): bool {
		if ( false === $result ) {
			self::fail_storage();
		}
		$this->assert_database();
		if ( 1 === $result && function_exists( 'wp_cache_delete' ) ) {
			wp_cache_delete( self::NAME, 'options' );
			wp_cache_delete( 'notoptions', 'options' );
		}
		return 1 === $result;
	}

	private function read_row(): ?object {
		global $wpdb;
		$row = $this->run_database_query(
			static fn (): mixed => $wpdb->get_row( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, self::NAME ) )
		);
		$this->assert_database();
		if ( null !== $row && ! is_object( $row ) ) {
			self::fail_storage();
		}
		return $row;
	}

	/**
	 * @template T
	 * @param callable(): T $query
	 * @return T
	 */
	private function run_database_query( callable $query ): mixed {
		global $wpdb;
		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) || ! isset( $wpdb->options ) ) {
			self::fail_storage( 'WordPress database is unavailable.' );
		}
		if ( property_exists( $wpdb, 'last_error' ) ) {
			$wpdb->last_error = '';
		}
		try {
			return $query();
		} catch ( BranchFailure $failure ) {
			if ( $failure->ambiguous && FailureReason::LOCK_STORAGE === $failure->reason ) {
				throw $failure;
			}
			self::fail_storage( 'WordPress updater database is unavailable.', $failure );
		} catch ( Throwable $failure ) {
			self::fail_storage( 'WordPress updater database is unavailable.', $failure );
		}
	}

	private static function new_token(): string {
		return sprintf( '%d.%09d%09d%09d', time(), random_int( 0, 999999999 ), random_int( 0, 999999999 ), random_int( 0, 999999999 ) );
	}

	private function assert_database(): void {
		global $wpdb;
		if ( property_exists( $wpdb, 'last_error' ) && '' !== trim( (string) $wpdb->last_error ) ) {
			self::fail_storage();
		}
	}

	private static function fail_storage( string $message = 'WordPress updater database is unavailable.', ?Throwable $previous = null ): never {
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed internal lock storage message and closed FailureReason; never rendered directly.
		throw BranchFailure::ambiguous( FailureReason::LOCK_STORAGE, $message, $previous );
	}

	private static function fail_release( string $message, ?Throwable $previous = null ): never {
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed internal lock release message and closed FailureReason; never rendered directly.
		throw BranchFailure::ambiguous( FailureReason::LOCK_RELEASE, $message, $previous );
	}
}
