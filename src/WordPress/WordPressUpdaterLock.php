<?php

declare(strict_types=1);

namespace RAN\WPBranchUpdater\V1\WordPress;

use RAN\WPBranchUpdater\V1\Contract\MutationLock;
use RAN\WPBranchUpdater\V1\Runtime\BranchDeploymentLockReleaseFailure;
use RAN\WPBranchUpdater\V1\Runtime\BranchDeploymentLockStorageFailure;
use RAN\WPBranchUpdater\V1\Runtime\FailureReason;
use RAN\WPBranchUpdater\V1\Runtime\ReasonedFailure;
use RuntimeException;
use Throwable;

/**
 * Exact-token auto_updater.lock adapter, including stale-token and option-cache behaviour.
 *
 * WordPress Core's WP_Upgrader::create_lock() reclaims expired rows through
 * release_lock(), which calls delete_option() by name. If Core observed the
 * expired token before an adapter reclaimed it, Core can delete the new owner.
 * Exact-token releases protect adapter callers from each other's stale reads.
 */
class WordPressUpdaterLock implements MutationLock {
	private const NAME             = 'auto_updater.lock';
	private const TIMEOUT          = 3600;
	private const ACQUIRE_ATTEMPTS = 3;

	private ?FailureReason $contention_reason = null;

	/**
	 * Execute one callback while holding the exact auto_updater.lock token.
	 *
	 * Preserves storage failures (`LOCK_STORAGE`) rather than collapsing them to
	 * release failures (`LOCK_RELEASE`), keeping any operation failure as cause.
	 *
	 * @throws ReasonedFailure                    When the lock is held, its stored token is invalid, or expired-lock takeover fails.
	 * @throws BranchDeploymentLockStorageFailure When database access fails during acquire or release.
	 * @throws BranchDeploymentLockReleaseFailure When exact-token ownership cannot be released.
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
			} catch ( BranchDeploymentLockStorageFailure $failure ) {
				if ( null === $operation_failure ) {
					throw $failure;
				}
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Preserve the operation failure as the exception cause, not rendered output.
				throw new BranchDeploymentLockStorageFailure( $failure->getMessage(), 0, $operation_failure );
			} catch ( Throwable $failure ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Preserve the previous Throwable as the exception cause, not rendered output.
				throw new BranchDeploymentLockReleaseFailure( 'WordPress updater lock release failed.', 0, $operation_failure ?? $failure );
			}
			if ( ! $released ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Preserve the operation failure as the exception cause, not rendered output.
				throw new BranchDeploymentLockReleaseFailure( 'WordPress updater lock could not be released.', 0, $operation_failure );
			}
		}
	}

	/**
	 * Return the active lock token when valid and unexpired, or null otherwise.
	 *
	 * Clears `$wpdb->last_error` before reading and rejects leading-zero or
	 * overflowing timestamps without float coercion.
	 *
	 * @throws BranchDeploymentLockStorageFailure When reading lock storage fails.
	 */
	public function current_token(): ?string {
		$row       = $this->read_row();
		$stored    = $row->option_value ?? null;
		$timestamp = self::token_timestamp( $stored );
		return is_string( $stored ) && null !== $timestamp && $timestamp > time() - self::TIMEOUT ? $stored : null;
	}

	/**
	 * Acquire only an absent row. Present rows, including expired or malformed
	 * tokens, belong to their existing owner/recovery policy and are never reclaimed.
	 * Database failure throws; null means occupancy, not permission to proceed.
	 */
	public function try_acquire_without_reclaim(): ?string {
		$token = self::new_token();
		return $this->insert( $token ) ? $token : null;
	}

	/**
	 * Acquire an exact lock token, reclaiming only valid expired tokens.
	 *
	 * @throws ReasonedFailure                    With `lock_held`, `lock_token_invalid`, `lock_stale_release_failed`, or `lock_stale_reinsert_failed` on contention.
	 * @throws BranchDeploymentLockStorageFailure When database access fails or throws.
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
				// The owner can release between our failed INSERT and the read.
				$stale_failure = null;
				continue;
			}
			$stored    = $row->option_value ?? null;
			$timestamp = self::token_timestamp( $stored );
			if ( ! is_string( $stored ) || null === $timestamp ) {
				$this->contention_reason = FailureReason::LOCK_TOKEN_INVALID;
				throw $this->contention_failure();
			}
			if ( $timestamp > time() - self::TIMEOUT ) {
				$this->contention_reason = FailureReason::LOCK_HELD;
				throw $this->contention_failure();
			}
			if ( ! $this->release( $stored ) ) {
				$stale_failure = FailureReason::LOCK_STALE_RELEASE_FAIL;
				continue;
			}
			if ( $this->insert( $token ) ) {
				return $token;
			}
			$stale_failure = FailureReason::LOCK_STALE_REINSERT_FAIL;
			// The expired row changed or another caller won the insert. Recheck current ownership.
		}
		if ( null !== $stale_failure ) {
			$row = $this->read_row();
			if ( null !== $row ) {
				$stored    = $row->option_value ?? null;
				$timestamp = self::token_timestamp( $stored );
				if ( ! is_string( $stored ) || null === $timestamp ) {
					$this->contention_reason = FailureReason::LOCK_TOKEN_INVALID;
					throw $this->contention_failure();
				}
				if ( $timestamp > time() - self::TIMEOUT ) {
					$this->contention_reason = FailureReason::LOCK_HELD;
					throw $this->contention_failure();
				}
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
	 * @throws BranchDeploymentLockStorageFailure When database access fails or throws.
	 */
	public function release( string $token ): bool {
		global $wpdb;
		$result = $this->run_database_query(
			static fn (): int|false => $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name = %s AND CAST(option_value AS BINARY) = %s', $wpdb->options, self::NAME, $token ) )
		);
		return $this->changed_row( $result );
	}

	/** Core retains its established diagnostic without retaining the algorithm. */
	protected function contention_failure(): RuntimeException {
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- A closed reason id is recorded outcome data, not rendered output.
		return new ReasonedFailure( 'WordPress updater is already running.', ( $this->contention_reason ?? FailureReason::LOCK_HELD )->value );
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
			throw new BranchDeploymentLockStorageFailure( 'WordPress updater database is unavailable.' );
		}
		$this->assert_database();
		if ( 1 === $result ) {
			$this->invalidate_option_cache();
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
			throw new BranchDeploymentLockStorageFailure( 'WordPress updater database is unavailable.' );
		}
		return $row;
	}

	/**
	 * Run one database query after resetting $wpdb->last_error, wrapping raw failures as storage errors.
	 *
	 * @template T
	 * @param callable(): T $query
	 * @return T
	 */
	private function run_database_query( callable $query ): mixed {
		$this->database();
		try {
			return $query();
		} catch ( BranchDeploymentLockStorageFailure $failure ) {
			throw $failure;
		} catch ( Throwable $failure ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Preserve the database Throwable as internal exception cause, not rendered output.
			throw new BranchDeploymentLockStorageFailure( 'WordPress updater database is unavailable.', 0, $failure );
		}
	}

	private static function new_token(): string {
		// Core compares the option numerically to its expiry timestamp. Keep the timestamp
		// as the integer part and use a random decimal fraction for exact-token ownership.
		return sprintf( '%d.%09d%09d%09d', time(), random_int( 0, 999999999 ), random_int( 0, 999999999 ), random_int( 0, 999999999 ) );
	}

	/** Parse a lock token's integer timestamp without float coercion or overflow. */
	private static function token_timestamp( mixed $token ): ?int {
		if ( ! is_string( $token ) || 1 !== preg_match( '/\A([1-9][0-9]{0,18})(?:\.[0-9]{27})?\z/D', $token, $matches ) ) {
			return null;
		}
		$timestamp = filter_var( $matches[1], FILTER_VALIDATE_INT );
		return is_int( $timestamp ) ? $timestamp : null;
	}

	private function database(): void {
		global $wpdb;
		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) || ! isset( $wpdb->options ) ) {
			throw new BranchDeploymentLockStorageFailure( 'WordPress database is unavailable.' );
		}
		if ( property_exists( $wpdb, 'last_error' ) ) {
			$wpdb->last_error = '';
		}
	}

	private function assert_database(): void {
		global $wpdb;
		if ( property_exists( $wpdb, 'last_error' ) && '' !== trim( (string) $wpdb->last_error ) ) {
			throw new BranchDeploymentLockStorageFailure( 'WordPress updater database is unavailable.' );
		}
	}

	private function invalidate_option_cache(): void {
		if ( function_exists( 'wp_cache_delete' ) ) {
			wp_cache_delete( self::NAME, 'options' );
			wp_cache_delete( 'notoptions', 'options' );
		}
	}
}
