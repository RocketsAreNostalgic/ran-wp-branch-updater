<?php
/**
 * Recording WordPressUpdaterLock test double for standalone entrypoint proofs.
 *
 * Counts lock acquisitions and optionally throws a configured lock failure
 * without touching a WordPress database.
 */

declare(strict_types=1);

namespace RAN\WPBranchUpdater\V1\Tests\Support;

use RAN\WPBranchUpdater\V1\WordPress\WordPressUpdaterLock;
use Throwable;

/**
 * In-memory WordPressUpdaterLock double that records run() invocations and supports fault injection.
 */
final class RecordingUpdaterLock extends WordPressUpdaterLock {
	public int $calls = 0;

	/**
	 * @param ?Throwable $failure Optional failure thrown instead of running the operation.
	 */
	public function __construct(
		private ?Throwable $failure = null,
	) {}

	/**
	 * Record one lock invocation and either throw the configured failure or execute the operation.
	 *
	 * @template T
	 * @param callable(): T $operation
	 * @return T
	 */
	public function run( callable $operation ): mixed {
		++$this->calls;
		if ( null !== $this->failure ) {
			throw $this->failure;
		}
		return $operation();
	}
}
