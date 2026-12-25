<?php

declare(strict_types=1);

namespace RAN\WPBranchUpdater\V1\WordPress;

use RAN\UpdaterSupport\V1\WordPressUpdaterLock as SharedUpdaterLock;
use RAN\UpdaterSupport\V1\WordPressUpdaterLockException;
use RAN\WPBranchUpdater\V1\Runtime\BranchFailure;
use RAN\WPBranchUpdater\V1\Runtime\FailureReason;
use RuntimeException;
use Throwable;

/**
 * Exact-token auto_updater.lock adapter translating shared lock outcomes into BranchFailure.
 *
 * Delegates CAS acquisition, core_updater.lock guarding, and multisite scope pinning to
 * RAN\UpdaterSupport\V1\WordPressUpdaterLock while preserving BranchFailure semantics and run().
 */
class WordPressUpdaterLock extends SharedUpdaterLock {

	private ?FailureReason $contention_reason = null;
	private static bool $retain_lock          = false;

	/**
	 * Clear any prior retain-lock signal before entering a host-managed mutation lock guard.
	 */
	public static function clear_retained_lock(): void {
		self::$retain_lock = false;
	}

	/**
	 * Signal an active run() guard to retain auto_updater.lock after a failed temporary-backup restore.
	 *
	 * @internal
	 */
	public static function retain_lock(): void {
		self::$retain_lock = true;
	}

	/**
	 * Signal an active run() shutdown guard to retain auto_updater.lock after a failed crash recovery.
	 *
	 * @internal
	 */
	public static function retain_lock_on_shutdown(): void {
		self::retain_lock();
	}

	/**
	 * Execute one callback while holding the exact auto_updater.lock token.
	 *
	 * Preserves storage failures (LOCK_STORAGE) rather than collapsing them to
	 * release failures (LOCK_RELEASE), keeping any operation failure as cause.
	 * Registers a disarmed-on-normal-exit shutdown callback at PHP_INT_MAX so a
	 * fatal error bypassing finally releases the lock unless recovery failed, and
	 * skips lock release on normal return when retain_lock() was signaled.
	 *
	 * @template T
	 * @param callable(): T $operation
	 * @return T
	 * @throws BranchFailure When the lock is held/invalid, or lock storage/release is ambiguous.
	 */
	public function run( callable $operation ): mixed {
		$token = $this->acquire();
		self::clear_retained_lock();
		$operation_failure = null;
		$shutdown_armed    = true;
		$shutdown_release  = function () use ( $token, &$shutdown_armed ): void {
			if ( ! $shutdown_armed ) {
				return;
			}
			$shutdown_armed = false;
			if ( self::take_retained_lock() ) {
				return;
			}
			try {
				$this->release( $token );
			} catch ( Throwable ) {
				// Best-effort release on fatal shutdown; never mask the engine fatal.
				return;
			}
		};
		if ( function_exists( 'add_action' ) ) {
			add_action( 'shutdown', $shutdown_release, PHP_INT_MAX, 0 );
		}
		try {
			return $operation();
		} catch ( Throwable $failure ) {
			$operation_failure = $failure;
			throw $failure;
		} finally {
			$shutdown_armed = false;
			$retain         = self::take_retained_lock();
			if ( function_exists( 'remove_action' ) ) {
				remove_action( 'shutdown', $shutdown_release, PHP_INT_MAX );
			}
			if ( ! $retain ) {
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
	}

	/**
	 * Return the active lock token when valid and unexpired, or null otherwise.
	 *
	 * @throws BranchFailure When reading lock storage fails (LOCK_STORAGE, ambiguous).
	 */
	public function current_token(): ?string {
		try {
			return parent::current_token();
		} catch ( WordPressUpdaterLockException $failure ) {
			self::fail_storage( $failure->getMessage(), $failure->getPrevious() );
		}
	}

	/**
	 * Verify that auto_updater.lock is still present, unexpired, and byte-equal to $token.
	 *
	 * @throws BranchFailure When reading lock storage fails (LOCK_STORAGE, ambiguous).
	 */
	public function verify( string $token ): bool {
		try {
			return parent::verify( $token );
		} catch ( WordPressUpdaterLockException $failure ) {
			self::fail_storage( $failure->getMessage(), $failure->getPrevious() );
		}
	}

	/**
	 * Acquire an exact lock token, refusing active Core upgrades and reclaiming only valid expired tokens.
	 *
	 * @throws RuntimeException When the lock is held, malformed, or expired-lock takeover fails.
	 * @throws BranchFailure    When database access fails (LOCK_STORAGE, ambiguous).
	 */
	public function acquire(): string {
		$this->contention_reason = FailureReason::LOCK_HELD;
		try {
			return parent::acquire();
		} catch ( WordPressUpdaterLockException $failure ) {
			if ( $failure->is_ambiguous() ) {
				self::fail_storage( $failure->getMessage(), $failure->getPrevious() );
			}
			$this->contention_reason = match ( $failure->reason() ) {
				'lock_token_invalid'         => FailureReason::LOCK_TOKEN_INVALID,
				'core_lock_held'             => FailureReason::CORE_LOCK_HELD,
				'core_lock_invalid'          => FailureReason::CORE_LOCK_INVALID,
				'lock_stale_release_failed'  => FailureReason::LOCK_STALE_RELEASE_FAIL,
				'lock_stale_reinsert_failed' => FailureReason::LOCK_STALE_REINSERT_FAIL,
				default                      => FailureReason::LOCK_HELD,
			};
			throw $this->contention_failure();
		}
	}

	/**
	 * Release the lock row only when its exact stored token matches.
	 *
	 * @throws BranchFailure When database access fails (LOCK_STORAGE, ambiguous).
	 */
	public function release( string $token ): bool {
		try {
			return parent::release( $token );
		} catch ( WordPressUpdaterLockException $failure ) {
			self::fail_storage( $failure->getMessage(), $failure->getPrevious() );
		}
	}

	/**
	 * Read the raw stored auto_updater.lock option_value directly from $wpdb, or null when absent.
	 *
	 * @throws BranchFailure When reading lock storage fails (LOCK_STORAGE, ambiguous).
	 */
	protected function read_lock_value(): ?string {
		try {
			return parent::read_lock_value();
		} catch ( WordPressUpdaterLockException $failure ) {
			self::fail_storage( $failure->getMessage(), $failure->getPrevious() );
		}
	}

	/** Core retains its established diagnostic without retaining the algorithm. */
	protected function contention_failure(): RuntimeException {
		return new BranchFailure( 'WordPress updater is already running.', $this->contention_reason ?? FailureReason::LOCK_HELD );
	}

	/**
	 * Return and clear whether a failed temporary-backup restore requested retaining auto_updater.lock.
	 *
	 * Custom BranchHost::with_lock() implementations can call clear_retained_lock() after acquiring
	 * the lock, register their shutdown fallback at a priority later than 9 (such as PHP_INT_MAX,
	 * after WordPressCorePackageExecutor's priority-9 crash recovery), and disarm/remove that
	 * shutdown fallback before finally calls take_retained_lock() — reading clears the signal, so
	 * only one path may consume it.
	 *
	 * @phpstan-impure
	 */
	public static function take_retained_lock(): bool {
		$retain            = self::$retain_lock;
		self::$retain_lock = false;
		return $retain;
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
