<?php
/**
 * Recording WordPressUpdaterLock test double for standalone entrypoint proofs.
 *
 * Counts lock acquisitions, runs optional pre-operation callbacks, and throws
 * configured lock failures without touching a WordPress database.
 */

declare(strict_types=1);

namespace RAN\WPBranchUpdater\V1\Tests\Support;

use Closure;
use RAN\WPBranchUpdater\V1\WordPress\WordPressUpdaterLock;
use Throwable;

/**
 * In-memory WordPressUpdaterLock double that records run() invocations and supports fault injection.
 */
final class RecordingUpdaterLock extends WordPressUpdaterLock {
	public int $calls = 0;

	/**
	 * @param ?Throwable             $failure Optional failure thrown instead of running the operation.
	 * @param (Closure(): void)|null $on_lock Optional callback invoked before failure or operation dispatch.
	 */
	public function __construct(
		private ?Throwable $failure = null,
		private ?Closure $on_lock = null,
	) {}

	/**
	 * Record one lock invocation, run any pre-operation callback, and execute or fail.
	 *
	 * @template T
	 * @param callable(): T $operation
	 * @return T
	 */
	public function run( callable $operation ): mixed {
		++$this->calls;
		if ( null !== $this->on_lock ) {
			( $this->on_lock )();
		}
		if ( null !== $this->failure ) {
			throw $this->failure;
		}
		return $operation();
	}
}
