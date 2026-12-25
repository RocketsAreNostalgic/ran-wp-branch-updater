<?php

declare(strict_types=1);

namespace RAN\WPBranchUpdater\V1\Contract;

use RAN\WPBranchUpdater\V1\Archive\PreparedArchive;
use RAN\WPBranchUpdater\V1\Runtime\FailureReason;
use RAN\WPBranchUpdater\V1\Runtime\Outcome;

/** Host-owned source, target-state, policy, locking, and attempt-journaling boundary. */
interface BranchHost {

	public function acquire_archive(): PreparedArchive;

	public function verify_current_head(): void;

	/**
	 * Read the target snapshot for one lifecycle phase.
	 *
	 * @param 'pre_lock'|'locked'|'installed'|'restored' $phase
	 * @return array{identifier:string,version:string,active:bool,network_active?:bool}|null
	 */
	public function read_target( string $phase ): ?array;

	public function assert_mutation_allowed(): void;

	public function adopt_managed( string $identifier ): bool;

	/**
	 * Execute one synchronous operation while holding the host's mutation lock.
	 *
	 * @template T
	 * @param callable(): T $operation
	 * @return T
	 */
	public function with_lock( callable $operation ): mixed;

	public function record_resolved_ref( string $ref ): void;

	public function mark_mutation_started(): void;

	public function finish( Outcome|string $outcome, ?FailureReason $reason = null, ?string $detail = null, bool $cleanup_failed = false ): void;
}
