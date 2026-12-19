<?php

declare(strict_types=1);

namespace RAN\WPBranchUpdater\V1\Runtime;

use RAN\WPBranchUpdater\V1\Contract\AdmittedArchiveSource;
use RAN\WPBranchUpdater\V1\Contract\AdmittedAttemptJournal;
use RAN\WPBranchUpdater\V1\Contract\AdmittedPackageExecutor;
use RAN\WPBranchUpdater\V1\Contract\AdmittedTargetFacts;
use RAN\WPBranchUpdater\V1\Contract\MutationLock;

/** Public declaration-to-terminal-operation entry point. */
final class BranchUpdater {
	public const ADMITTED_API_VERSION = 5;

	private function __construct() {}

	/** Create the single deployable attempt allowed to complete one already-admitted declaration. */
	public static function for_admitted_attempt(
		BranchDeploymentDeclaration $deployment,
		AdmittedAttemptJournal $journal,
		AdmittedArchiveSource $archives,
		AdmittedTargetFacts $target,
		AdmittedPackageExecutor $executor,
		MutationLock $lock
	): BranchDeployment {
		return new BranchDeployment( new AdmittedBranchRunner( $journal, $archives, $target, $executor, $lock ), $deployment );
	}
}
