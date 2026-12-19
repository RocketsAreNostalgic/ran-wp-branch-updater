<?php

declare(strict_types=1);

namespace RAN\WPBranchUpdater\V1\Runtime;

/** One source declaration handle; deploy() is the only mutation entry point. */
final class BranchDeployment {
	/** This handle's own last reason; the runner is shared by every handle of an updater. */
	private ?AdmittedFailureReason $last_reason = null;

	public function __construct(
		private readonly AdmittedBranchRunner $runner,
		private readonly BranchDeploymentDeclaration $declaration
	) {}

	/** The durable admitted attempt key, stable before and after deploy(). */
	public function attempt_id(): string {
		return $this->declaration->attempt_id;
	}

	/** The reason for the last deploy() outcome, if the runner recorded one. Detail is untrusted text: escape it. */
	public function last_reason(): ?AdmittedFailureReason {
		return $this->last_reason;
	}

	/**
	 * Returns the runner's closed terminal outcome.
	 *
	 * Ambiguous durability failures (`AdmittedBranchDurabilityFailure`,
	 * `BranchDeploymentJournalFailure`, `BranchDeploymentLockReleaseFailure`,
	 * `BranchDeploymentLockStorageFailure`) propagate with a closed `reason()`
	 * and `last_reason()` set; invalid terminal overrides or consumed-runner
	 * reuse also throw before execution.
	 */
	public function deploy( ?string $expected_commit = null, ?string $operation = null, ?string $selected_commit = null, ?string $expected_identifier = null, ?bool $allow_working_copy = null ): string {
		$this->last_reason = null;
		if (
			( null !== $expected_commit && $expected_commit !== $this->declaration->expected_head )
			|| ( null !== $operation && $operation !== $this->declaration->operation )
			|| ( null !== $selected_commit && $selected_commit !== $this->declaration->selected_commit )
			|| ( null !== $expected_identifier && $expected_identifier !== $this->declaration->expected_identifier )
			|| ( null !== $allow_working_copy && $allow_working_copy !== $this->declaration->allow_working_copy )
		) {
			throw new \InvalidArgumentException( 'The admitted deployment terminal declaration does not match.' );
		}
		// A refused call (an already consumed admitted runner) never ran, so it has no reason of its own.
		$started = ! $this->runner->is_consumed();
		try {
			return $this->runner->run( $this->declaration );
		} finally {
			$this->last_reason = $started ? $this->runner->last_reason() : null;
		}
	}
}
