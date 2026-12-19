<?php
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Standalone process-local variables never enter WordPress runtime; declarations remain checked.
declare(strict_types=1);

require dirname( __DIR__ ) . '/vendor/autoload.php';

use RAN\WPBranchUpdater\V1\Archive\ArchiveValidator;
use RAN\WPBranchUpdater\V1\Archive\PreparedArchive;
use RAN\WPBranchUpdater\V1\Contract\AdmittedArchiveSource;
use RAN\WPBranchUpdater\V1\Contract\AdmittedAttemptJournal;
use RAN\WPBranchUpdater\V1\Contract\AdmittedAttemptReasonJournal;
use RAN\WPBranchUpdater\V1\Contract\AdmittedBranchArtifact;
use RAN\WPBranchUpdater\V1\Contract\AdmittedPackageExecutor;
use RAN\WPBranchUpdater\V1\Contract\AdmittedTargetFacts;
use RAN\WPBranchUpdater\V1\Contract\MutationLock;
use RAN\WPBranchUpdater\V1\GitHubFixtureProvider;
use RAN\WPBranchUpdater\V1\Persistence\BranchDeploymentJournalFailure;
use RAN\WPBranchUpdater\V1\Runtime\AdmittedBranchDurabilityFailure;
use RAN\WPBranchUpdater\V1\Runtime\AdmittedBranchStageFailure;
use RAN\WPBranchUpdater\V1\Runtime\AdmittedFailureReason;
use RAN\WPBranchUpdater\V1\Runtime\BranchDeploymentDeclaration;
use RAN\WPBranchUpdater\V1\Runtime\BranchDeploymentLockReleaseFailure;
use RAN\WPBranchUpdater\V1\Runtime\BranchDeploymentLockStorageFailure;
use RAN\WPBranchUpdater\V1\Runtime\BranchUpdater;
use RAN\WPBranchUpdater\V1\Runtime\CorePackageExecutionFailure;
use RAN\WPBranchUpdater\V1\Runtime\CorePackageExecutionResult;
use RAN\WPBranchUpdater\V1\Runtime\FailureReason;
use RAN\WPBranchUpdater\V1\Runtime\ReasonedFailure;

$assert = static function ( bool $actual, string $message ): void {
	if ( ! $actual ) {
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- CLI assertion diagnostics are not HTML; preserve the actual failing fixture detail.
		throw new RuntimeException( 'FAIL: ' . $message );
	}
};

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- These test-only fault-injection doubles share one standalone behavioral proof.
class RAN_WP_Branch_Updater_ReasonJournal implements AdmittedAttemptJournal {
	public int $fences = 0;
	/** @var list<string> */
	public array $finished = array();
	public function record_resolved_ref( string $ref ): void {}
	public function mark_mutation_started(): void {
		++$this->fences;
	}
	public function finish( string $code ): void {
		$this->finished[] = $code;
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- These test-only fault-injection doubles share one standalone behavioral proof.
final class RAN_WP_Branch_Updater_ReasonAwareJournal extends RAN_WP_Branch_Updater_ReasonJournal implements AdmittedAttemptReasonJournal {
	/** @var list<array{string,AdmittedFailureReason}> */
	public array $reasoned = array();
	public function finish_with_reason( string $code, AdmittedFailureReason $reason ): void {
		$this->reasoned[] = array( $code, $reason );
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- These test-only fault-injection doubles share one standalone behavioral proof.
class RAN_WP_Branch_Updater_ReasonFailingJournal extends RAN_WP_Branch_Updater_ReasonJournal {
	public function finish( string $code ): void {
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Test-only fixed fault text; the failure is never rendered.
		throw new BranchDeploymentJournalFailure( 'private terminal journal text ' . strlen( $code ) );
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- These test-only fault-injection doubles share one standalone behavioral proof.
final class RAN_WP_Branch_Updater_ReasonPlainFailingJournal extends RAN_WP_Branch_Updater_ReasonJournal {
	public function finish( string $code ): void {
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Test-only fixed fault text; the failure is never rendered.
		throw new RuntimeException( 'plain terminal journal text ' . strlen( $code ) );
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- These test-only fault-injection doubles share one standalone behavioral proof.
final class RAN_WP_Branch_Updater_ReasonAwareFailingJournal extends RAN_WP_Branch_Updater_ReasonFailingJournal implements AdmittedAttemptReasonJournal {
	public function finish_with_reason( string $code, AdmittedFailureReason $reason ): void {
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Test-only fixed fault text; the failure is never rendered.
		throw new AdmittedBranchDurabilityFailure( 'private terminal durability text ' . strlen( $code ) . strlen( $reason->reason->value ) );
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- These test-only fault-injection doubles share one standalone behavioral proof.
final class RAN_WP_Branch_Updater_ReasonArtifact implements AdmittedBranchArtifact {
	public int $cleanups = 0;
	public function __construct( private ?Throwable $cleanup_failure = null, private ?Throwable $custody_failure = null ) {}
	public function resolved_ref(): string {
		return 'abc123'; }
	public function expected_version(): string {
		return '1.2.3'; }
	public function assert_unchanged(): void {
		if ( null !== $this->custody_failure ) {
			throw $this->custody_failure;
		}
	}
	public function cleanup(): void {
		++$this->cleanups;
		if ( null !== $this->cleanup_failure ) {
			throw $this->cleanup_failure;
		}
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Test host supplies the admitted archive contract.
final class RAN_WP_Branch_Updater_ReasonZipSource implements AdmittedArchiveSource {
	public function __construct( private GitHubFixtureProvider $provider, private string $directory, private int $limit = 10485760 ) {}
	public function prepare( BranchDeploymentDeclaration $deployment, ?array $baseline ): AdmittedBranchArtifact {
		try {
			return PreparedArchive::download_and_validate( $this->provider->prepare( $deployment ), $deployment, $this->directory, $this->limit );
		} catch ( RuntimeException $failure ) {
			$cause = ReasonedFailure::find( $failure );
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Closed archive reasons are recorded as data.
			throw new AdmittedBranchStageFailure( 'archive_integrity_failed', $cause->reason ?? FailureReason::ARCHIVE_PREPARE_FAILED->value, $cause?->detail );
		}
	}
	public function verify_current_head(): void {}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- These test-only fault-injection doubles share one standalone behavioral proof.
final class RAN_WP_Branch_Updater_ReasonArchives implements AdmittedArchiveSource {
	public function __construct( private RAN_WP_Branch_Updater_ReasonArtifact $artifact, private ?Throwable $failure ) {}
	public function prepare( BranchDeploymentDeclaration $deployment, ?array $baseline ): AdmittedBranchArtifact {
		if ( null !== $this->failure ) {
			throw $this->failure;
		}
		return $this->artifact;
	}
	public function verify_current_head(): void {}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- These test-only fault-injection doubles share one standalone behavioral proof.
final class RAN_WP_Branch_Updater_ReasonTarget implements AdmittedTargetFacts {
	public function target_directory( BranchDeploymentDeclaration $deployment ): string {
		return $this->o['target_directory'] ?? rtrim( sys_get_temp_dir(), '/\\' ) . '/ran-branch-reason-absent-' . $deployment->slug;
	}
	/**
	 * @param array{identifier:string,version:string,active:bool}|null $baseline
	 * @param array<string,mixed> $o
	 */
	public function __construct( private ?array $baseline, private array $o ) {}
	public function assert_mutation_allowed(): void {}
	public function frozen_target( BranchDeploymentDeclaration $deployment, bool $defer_existing ): ?array {
		return $this->baseline;
	}
	public function maintenance_active(): bool {
		return (bool) ( $this->o['maintenance_active'] ?? false );
	}
	public function recheck_managed( BranchDeploymentDeclaration $deployment ): void {}
	public function installed( BranchDeploymentDeclaration $deployment ): array {
		return array(
			'identifier' => $this->o['installed_identifier'] ?? 'demo/demo.php',
			'version'    => '1.2.3',
			'active'     => false,
		);
	}
	public function baseline_now( BranchDeploymentDeclaration $deployment, array $baseline ): ?array {
		if ( isset( $this->o['baseline_now_failure'] ) && $this->o['baseline_now_failure'] instanceof Throwable ) {
			throw $this->o['baseline_now_failure'];
		}
		return array_key_exists( 'baseline_now', $this->o ) ? $this->o['baseline_now'] : $baseline;
	}
	public function adopt( BranchDeploymentDeclaration $deployment ): bool {
		return $this->o['adopt'] ?? true;
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- These test-only fault-injection doubles share one standalone behavioral proof.
final class RAN_WP_Branch_Updater_ReasonExecutor implements AdmittedPackageExecutor {
	public int $executions       = 0;
	private int $preflight_calls = 0;
	public function __construct(
		private CorePackageExecutionResult $result,
		private ?Throwable $preflight,
		private ?Throwable $execution = null,
		private ?Throwable $locked_preflight = null
	) {}
	public function preflight( BranchDeploymentDeclaration $deployment, AdmittedBranchArtifact $artifact ): void {
		++$this->preflight_calls;
		if ( 1 === $this->preflight_calls && null !== $this->preflight ) {
			throw $this->preflight;
		}
		if ( 2 === $this->preflight_calls && null !== $this->locked_preflight ) {
			throw $this->locked_preflight;
		}
	}
	public function execute( BranchDeploymentDeclaration $deployment, ?array $baseline, AdmittedBranchArtifact $artifact ): CorePackageExecutionResult {
		++$this->executions;
		if ( null !== $this->execution ) {
			throw $this->execution;
		}
		return $this->result;
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- These test-only fault-injection doubles share one standalone behavioral proof.
final class RAN_WP_Branch_Updater_ReasonLock implements MutationLock {
	public function __construct( private ?Throwable $failure ) {}
	public function run( callable $operation ): mixed {
		if ( null !== $this->failure ) {
			throw $this->failure;
		}
		return $operation();
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- These test-only fault-injection doubles share one standalone behavioral proof.
final class RAN_WP_Branch_Updater_ReasonFixtures {
	public const BASELINE = array(
		'identifier' => 'demo/demo.php',
		'version'    => '1.0.0',
		'active'     => false,
	);

	/**
	 * Run one admitted attempt through the public BranchUpdater path.
	 *
	 * @param array<string,mixed> $o Fixture options.
	 * @return array{string,?AdmittedFailureReason,RAN_WP_Branch_Updater_ReasonJournal,RAN_WP_Branch_Updater_ReasonArtifact,?Throwable}
	 */
	public static function run( array $o = array() ): array {
		$journal  = $o['journal'] ?? new RAN_WP_Branch_Updater_ReasonJournal();
		$artifact = new RAN_WP_Branch_Updater_ReasonArtifact( $o['cleanup_failure'] ?? null, $o['custody_failure'] ?? null );
		$baseline = array_key_exists( 'baseline', $o ) ? $o['baseline'] : ( 'install' === ( $o['operation'] ?? 'update' ) ? null : self::BASELINE );
		$theme    = 'theme' === ( $o['package_type'] ?? 'plugin' );
		$declared = new BranchDeploymentDeclaration( 'reason-attempt', $theme ? 'theme' : 'plugin', 'demo', 'acme/demo', 'fixture-1', 'main', isset( $o['selected_commit'] ) ? null : 'abc123', $o['operation'] ?? 'update', $o['subdirectory'] ?? null, $o['declared_identifier'] ?? ( $theme ? 'demo' : 'demo/demo.php' ), $o['selected_commit'] ?? null, $o['expected_identifier'] ?? null, $o['allow_working_copy'] ?? false );
		$bound    = BranchUpdater::for_admitted_attempt(
			$declared,
			$journal,
			$o['archives'] ?? new RAN_WP_Branch_Updater_ReasonArchives( $artifact, $o['prepare_failure'] ?? null ),
			new RAN_WP_Branch_Updater_ReasonTarget( $baseline, $o ),
			$o['executor'] ?? new RAN_WP_Branch_Updater_ReasonExecutor(
				$o['result'] ?? CorePackageExecutionResult::succeeded(),
				$o['preflight_failure'] ?? null,
				$o['execute_failure'] ?? null,
				$o['locked_preflight_failure'] ?? null
			),
			$o['lock'] ?? new RAN_WP_Branch_Updater_ReasonLock( $o['lock_failure'] ?? null )
		);
		$bound    = $theme ? $bound->theme( 'acme/demo', 'fixture-1', 'main', 'demo', $o['subdirectory'] ?? null ) : $bound->plugin( 'acme/demo', 'fixture-1', 'main', package_slug: 'demo', subdirectory: $o['subdirectory'] ?? null );
		$thrown   = null;
		try {
			$outcome = $bound->deploy();
		} catch ( Throwable $thrown ) {
			$outcome = 'thrown';
		}
		return array( $outcome, $bound->last_reason(), $journal, $artifact, $thrown );
	}
}

$check = static function ( string $label, array $options, string $outcome, FailureReason $reason, ?string $detail = null ) use ( $assert ): void {
	[$actual, $record, $journal] = RAN_WP_Branch_Updater_ReasonFixtures::run( $options );
	$assert( $outcome === $actual, $label . ': outcome code is unchanged (' . $actual . ')' );
	$assert( null !== $record && $reason === $record->reason && $detail === $record->detail && ! $record->cleanup_failed, $label . ': reason ' . $reason->value . ' is recorded' );
	$assert( array( $outcome ) === $journal->finished, $label . ': an old journal still receives only the closed code' );
};

// Old-journal compatibility: ignoring the new capability is exactly today's behaviour.
[$outcome, , $old] = RAN_WP_Branch_Updater_ReasonFixtures::run( array( 'result' => CorePackageExecutionResult::failed( CorePackageExecutionFailure::WORDPRESS_FAILED ) ) );
$assert( 'upgrader_failed' === $outcome && array( 'upgrader_failed' ) === $old->finished, 'an old journal finishes with the unchanged code' );
$aware              = new RAN_WP_Branch_Updater_ReasonAwareJournal();
[$outcome, $record] = RAN_WP_Branch_Updater_ReasonFixtures::run(
	array(
		'journal' => $aware,
		'result'  => CorePackageExecutionResult::failed( CorePackageExecutionFailure::WORDPRESS_FAILED, 'incompatible_archive' ),
	)
);
$assert( 'upgrader_failed' === $outcome && array() === $aware->finished && 1 === count( $aware->reasoned ), 'a reason-aware journal gets finish_with_reason instead of finish' );
$assert( 'upgrader_failed' === $aware->reasoned[0][0] && $record === $aware->reasoned[0][1], 'the journal receives the same code and the runner record' );
$aware_success = new RAN_WP_Branch_Updater_ReasonAwareJournal();
RAN_WP_Branch_Updater_ReasonFixtures::run( array( 'journal' => $aware_success ) );
$assert( array( 'deployed' ) === $aware_success->finished && array() === $aware_success->reasoned, 'success and reason-less outcomes use finish() even for a reason-aware journal' );
[$outcome, $record] = RAN_WP_Branch_Updater_ReasonFixtures::run();
$assert( 'deployed' === $outcome && null === $record, 'success carries no reason' );

// Real target markers through the admitted public path, independent of WordPress or a host.
$working_root = __DIR__ . '/build/working-copy-' . bin2hex( random_bytes( 4 ) );
// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create only this standalone fixture's isolated target.
mkdir( $working_root . '/demo', 0700, true );
try {
	foreach ( array( 'plugin', 'theme' ) as $package_type ) {
		foreach ( array( '.git', '.svn', '.hg', '.bzr' ) as $marker ) {
			foreach ( array( 'file', 'directory', 'symlink', 'dangling' ) as $kind ) {
				$marker_path = $working_root . '/demo/' . $marker;
				if ( 'directory' === $kind ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create only this fixture's version-control marker.
					mkdir( $marker_path, 0700 );
				} elseif ( 'file' === $kind ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Create only this fixture's version-control marker.
					file_put_contents( $marker_path, 'controlled marker' );
				} else {
					symlink( 'symlink' === $kind ? __FILE__ : $working_root . '/missing', $marker_path );
				}
				try {
					$aware                                    = new RAN_WP_Branch_Updater_ReasonAwareJournal();
					$executor                                 = new RAN_WP_Branch_Updater_ReasonExecutor( CorePackageExecutionResult::succeeded(), null );
					[$outcome, $record, , $artifact, $thrown] = RAN_WP_Branch_Updater_ReasonFixtures::run(
						array(
							'package_type'     => $package_type,
							'target_directory' => $working_root . '/demo',
							'journal'          => $aware,
							'executor'         => $executor,
						)
					);
					$assert( 'policy_blocked' === $outcome && null === $thrown, 'working copy refuses safely: ' . $package_type . '/' . $marker . '/' . $kind );
					$assert( null !== $record && 'target_is_working_copy' === $record->reason->value && null === $record->detail, 'working-copy refusal has only its stable closed reason' );
					$assert( 0 === $aware->fences && 0 === $executor->executions && 1 === $artifact->cleanups, 'working-copy refusal cleans without mutation' );
					$assert( 1 === count( $aware->reasoned ) && array( 'policy_blocked', $record ) === $aware->reasoned[0], 'working-copy refusal finishes once with the same reason' );
					$assert( file_exists( $marker_path ) || is_link( $marker_path ), 'refusal preserves the marker' );
					[$outcome, $record, $override_journal] = RAN_WP_Branch_Updater_ReasonFixtures::run(
						array(
							'package_type'       => $package_type,
							'target_directory'   => $working_root . '/demo',
							'allow_working_copy' => true,
						)
					);
					$assert( 'deployed' === $outcome && null === $record && 1 === $override_journal->fences, 'explicit admitted override survives declaration copies' );
				} finally {
					if ( 'directory' === $kind ) {
						// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove only this fixture's empty marker directory.
						rmdir( $marker_path );
					} else {
						// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only this fixture's marker file or link.
						unlink( $marker_path );
					}
				}
			}
		}
	}

	foreach ( array( '.git', '.svn', '.hg', '.bzr', 'composer.json' ) as $non_target_marker ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Ancestor metadata is a negative control owned by this fixture.
		file_put_contents( $working_root . '/' . $non_target_marker, '{}' );
		foreach ( array( 'demo', 'absent' ) as $target_slug ) {
			[$outcome, $record] = RAN_WP_Branch_Updater_ReasonFixtures::run(
				array(
					'operation'        => 'install',
					'target_directory' => $working_root . '/' . $target_slug,
				)
			);
			$assert( 'deployed' === $outcome && null === $record, 'ancestor metadata and absent install targets do not refuse' );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only this fixture's ancestor control.
		unlink( $working_root . '/' . $non_target_marker );
	}
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Composer metadata in the target is a negative control.
	file_put_contents( $working_root . '/demo/composer.json', '{}' );
	[$outcome] = RAN_WP_Branch_Updater_ReasonFixtures::run( array( 'target_directory' => $working_root . '/demo' ) );
	$assert( 'deployed' === $outcome, 'target composer metadata is not a working-copy marker' );
	// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only this fixture's metadata control.
	unlink( $working_root . '/demo/composer.json' );

	$late_lock                         = new class( $working_root ) implements MutationLock {
		public function __construct( private string $root ) {}
		public function run( callable $operation ): mixed {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Insert a marker at the admitted lock boundary.
			file_put_contents( $this->root . '/demo/.git', 'late marker' );
			return $operation();
		}
	};
	[$outcome, $record, $late_journal] = RAN_WP_Branch_Updater_ReasonFixtures::run(
		array(
			'target_directory' => $working_root . '/demo',
			'lock'             => $late_lock,
		)
	);
	$assert( 'policy_blocked' === $outcome && null !== $record && FailureReason::TARGET_IS_WORKING_COPY === $record->reason && 0 === $late_journal->fences, 'marker introduced at lock acquisition refuses before the fence' );
	// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only this fixture's late marker.
	unlink( $working_root . '/demo/.git' );

} finally {
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove only this fixture's empty target.
	rmdir( $working_root . '/demo' );
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove only this fixture's empty root.
	rmdir( $working_root );
}

// Core results: one reason per CorePackageExecutionFailure, detail passes through the screen.
$core_outcomes = array(
	'invalid_request'     => 'upgrader_failed',
	'wordpress_refused'   => 'upgrader_failed',
	'wordpress_failed'    => 'upgrader_failed',
	'wordpress_restored'  => 'upgrader_failed',
	'wordpress_uncertain' => 'restoration_uncertain',
	'operation_mismatch'  => 'restoration_uncertain',
);
foreach ( CorePackageExecutionFailure::cases() as $failure ) {
	$check(
		'core ' . $failure->value,
		array(
			'baseline' => RAN_WP_Branch_Updater_ReasonFixtures::BASELINE,
			'result'   => CorePackageExecutionResult::failed( $failure ),
		),
		$core_outcomes[ $failure->value ],
		FailureReason::for_core( $failure )
	);
}
$check(
	'pre-mutation INVALID_REQUEST theme_parent_missing on update stays upgrader_failed',
	array(
		'package_type' => 'theme',
		'baseline'     => array(
			'identifier' => 'demo',
			'version'    => '1.0.0',
			'active'     => false,
		),
		'result'       => CorePackageExecutionResult::failed( CorePackageExecutionFailure::INVALID_REQUEST, 'theme_parent_missing' ),
	),
	'upgrader_failed',
	FailureReason::CORE_INVALID_REQUEST,
	'theme_parent_missing'
);
$check(
	'pre-mutation INVALID_REQUEST theme_parent_missing on fresh install with absent target stays upgrader_failed',
	array(
		'package_type' => 'theme',
		'operation'    => 'install',
		'result'       => CorePackageExecutionResult::failed( CorePackageExecutionFailure::INVALID_REQUEST, 'theme_parent_missing' ),
	),
	'upgrader_failed',
	FailureReason::CORE_INVALID_REQUEST,
	'theme_parent_missing'
);
$check(
	'core failed with an upgrader code',
	array(
		'baseline' => RAN_WP_Branch_Updater_ReasonFixtures::BASELINE,
		'result'   => CorePackageExecutionResult::failed( CorePackageExecutionFailure::WORDPRESS_FAILED, 'copy_failed' ),
	),
	'upgrader_failed',
	FailureReason::CORE_WORDPRESS_FAILED,
	'copy_failed'
);
$check(
	'core detail is screened again by the record',
	array(
		'baseline' => RAN_WP_Branch_Updater_ReasonFixtures::BASELINE,
		'result'   => CorePackageExecutionResult::failed( CorePackageExecutionFailure::WORDPRESS_FAILED, '/var/www/secret/path' ),
	),
	'upgrader_failed',
	FailureReason::CORE_WORDPRESS_FAILED
);
foreach ( array(
	array( CorePackageExecutionFailure::WORDPRESS_FAILED, 'upgrader_failed' ),
	array( CorePackageExecutionFailure::WORDPRESS_REFUSED, 'upgrader_failed' ),
	array( CorePackageExecutionFailure::INVALID_REQUEST, 'upgrader_failed' ),
	array( CorePackageExecutionFailure::WORDPRESS_UNCERTAIN, 'restoration_uncertain' ),
	array( CorePackageExecutionFailure::OPERATION_MISMATCH, 'restoration_uncertain' ),
	array( CorePackageExecutionFailure::WORDPRESS_RESTORED, 'restoration_uncertain' ),
) as [$install_failure, $expected_install_outcome] ) {
	$check(
		'fresh install ' . $install_failure->value . ' with absent target',
		array(
			'operation' => 'install',
			'result'    => CorePackageExecutionResult::failed( $install_failure ),
		),
		$expected_install_outcome,
		FailureReason::for_core( $install_failure )
	);
}
// A fresh install that leaves a target directory or symlink on disk, or whose parent cannot prove absence, stays restoration_uncertain.
$partial_install_root = __DIR__ . '/build/partial-install-' . bin2hex( random_bytes( 4 ) );
// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create only this standalone fixture's isolated partial-install target.
mkdir( $partial_install_root . '/demo', 0700, true );
// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create an isolated parent directory to test unsearchable parent refusal.
mkdir( $partial_install_root . '/unsearchable/demo', 0700, true );
try {
	symlink( $partial_install_root . '/missing-target', $partial_install_root . '/dangling' );
	foreach ( array(
		'existing directory'                     => $partial_install_root . '/demo',
		'existing directory with trailing slash' => $partial_install_root . '/demo/',
		'dangling symlink'                       => $partial_install_root . '/dangling',
		'dangling symlink with trailing slash'   => $partial_install_root . '/dangling/',
		'missing parent directory'               => $partial_install_root . '/missing-parent/demo',
		'root slash path'                        => '/',
	) as $partial_label => $partial_target ) {
		foreach ( array( CorePackageExecutionFailure::WORDPRESS_FAILED, CorePackageExecutionFailure::WORDPRESS_REFUSED, CorePackageExecutionFailure::INVALID_REQUEST ) as $partial_failure ) {
			$check(
				'fresh install ' . $partial_failure->value . ' with ' . $partial_label,
				array(
					'operation'        => 'install',
					'target_directory' => $partial_target,
					'result'           => CorePackageExecutionResult::failed( $partial_failure ),
				),
				'restoration_uncertain',
				FailureReason::for_core( $partial_failure )
			);
		}
	}
	// An unsearchable parent hides whether the target exists and must fail closed to restoration_uncertain.
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Remove parent permissions to verify unsearchable parents fail closed.
	chmod( $partial_install_root . '/unsearchable', 0000 );
	clearstatcache( true, $partial_install_root . '/unsearchable' );
	// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Confirm non-root enforcement before running the unsearchable-parent assertion.
	if ( false === @scandir( $partial_install_root . '/unsearchable' ) ) {
		foreach ( array( 'demo', 'absent' ) as $hidden_name ) {
			foreach ( array( CorePackageExecutionFailure::INVALID_REQUEST, CorePackageExecutionFailure::WORDPRESS_FAILED, CorePackageExecutionFailure::WORDPRESS_REFUSED ) as $partial_failure ) {
				$check(
					'fresh install ' . $partial_failure->value . ' with unsearchable parent (' . $hidden_name . ')',
					array(
						'operation'        => 'install',
						'target_directory' => $partial_install_root . '/unsearchable/' . $hidden_name,
						'result'           => CorePackageExecutionResult::failed( $partial_failure ),
					),
					'restoration_uncertain',
					FailureReason::for_core( $partial_failure )
				);
			}
		}
	}
} finally {
	if ( is_dir( $partial_install_root . '/unsearchable' ) ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Restore permissions before removing fixture directories.
		chmod( $partial_install_root . '/unsearchable', 0700 );
	}
	if ( is_dir( $partial_install_root . '/unsearchable/demo' ) ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove only this fixture's hidden target directory.
		rmdir( $partial_install_root . '/unsearchable/demo' );
	}
	if ( is_dir( $partial_install_root . '/unsearchable' ) ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove only this fixture's unsearchable parent directory.
		rmdir( $partial_install_root . '/unsearchable' );
	}
	if ( is_link( $partial_install_root . '/dangling' ) ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only this fixture's dangling link.
		unlink( $partial_install_root . '/dangling' );
	}
	if ( is_dir( $partial_install_root . '/demo' ) ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove only this fixture's partial-install directory.
		rmdir( $partial_install_root . '/demo' );
	}
	if ( is_dir( $partial_install_root ) ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove only this fixture's root directory.
		rmdir( $partial_install_root );
	}
}
$check(
	'update missing baseline stays restoration_uncertain',
	array(
		'operation' => 'update',
		'baseline'  => null,
		'result'    => CorePackageExecutionResult::failed( CorePackageExecutionFailure::WORDPRESS_FAILED ),
	),
	'restoration_uncertain',
	FailureReason::CORE_WORDPRESS_FAILED
);
$check(
	'restored update with changed baseline stays restoration_uncertain',
	array(
		'baseline'     => RAN_WP_Branch_Updater_ReasonFixtures::BASELINE,
		'baseline_now' => array_merge( RAN_WP_Branch_Updater_ReasonFixtures::BASELINE, array( 'version' => '9.9.9' ) ),
		'result'       => CorePackageExecutionResult::failed( CorePackageExecutionFailure::WORDPRESS_RESTORED ),
	),
	'restoration_uncertain',
	FailureReason::BASELINE_CHANGED
);

// Restoration and postcondition checks.
$check(
	'unreadable baseline',
	array(
		'baseline'     => RAN_WP_Branch_Updater_ReasonFixtures::BASELINE,
		'baseline_now' => null,
		'result'       => CorePackageExecutionResult::failed( CorePackageExecutionFailure::WORDPRESS_FAILED ),
	),
	'restoration_uncertain',
	FailureReason::BASELINE_UNREADABLE
);
$check(
	'changed baseline',
	array(
		'baseline'     => RAN_WP_Branch_Updater_ReasonFixtures::BASELINE,
		'baseline_now' => array_merge( RAN_WP_Branch_Updater_ReasonFixtures::BASELINE, array( 'version' => '9.9.9' ) ),
		'result'       => CorePackageExecutionResult::failed( CorePackageExecutionFailure::WORDPRESS_FAILED ),
	),
	'restoration_uncertain',
	FailureReason::BASELINE_CHANGED
);
$check(
	'unreadable baseline retains core detail',
	array(
		'baseline'     => RAN_WP_Branch_Updater_ReasonFixtures::BASELINE,
		'baseline_now' => null,
		'result'       => CorePackageExecutionResult::failed( CorePackageExecutionFailure::WORDPRESS_FAILED, 'copy_failed' ),
	),
	'restoration_uncertain',
	FailureReason::BASELINE_UNREADABLE,
	'copy_failed'
);
$check(
	'changed baseline retains core detail',
	array(
		'baseline'     => RAN_WP_Branch_Updater_ReasonFixtures::BASELINE,
		'baseline_now' => array_merge( RAN_WP_Branch_Updater_ReasonFixtures::BASELINE, array( 'version' => '9.9.9' ) ),
		'result'       => CorePackageExecutionResult::failed( CorePackageExecutionFailure::WORDPRESS_FAILED, 'remove_old_failed' ),
	),
	'restoration_uncertain',
	FailureReason::BASELINE_CHANGED,
	'remove_old_failed'
);
$check(
	'changed baseline identifier with equal version and activation stays restoration_uncertain',
	array(
		'baseline'     => RAN_WP_Branch_Updater_ReasonFixtures::BASELINE,
		'baseline_now' => array_merge( RAN_WP_Branch_Updater_ReasonFixtures::BASELINE, array( 'identifier' => 'demo/other.php' ) ),
		'result'       => CorePackageExecutionResult::failed( CorePackageExecutionFailure::INVALID_REQUEST, 'theme_parent_missing' ),
	),
	'restoration_uncertain',
	FailureReason::BASELINE_CHANGED,
	'theme_parent_missing'
);
$check(
	'post-execute baseline_now throw does not overwrite recorded core reason',
	array(
		'baseline'             => RAN_WP_Branch_Updater_ReasonFixtures::BASELINE,
		'result'               => CorePackageExecutionResult::failed( CorePackageExecutionFailure::WORDPRESS_FAILED, 'copy_failed' ),
		'baseline_now_failure' => new RuntimeException( 'temporary facts read error' ),
	),
	'interrupted',
	FailureReason::CORE_WORDPRESS_FAILED,
	'copy_failed'
);
$check(
	'pre-mutation maintenance active records PREFLIGHT_MAINTENANCE_ACTIVE',
	array(
		'maintenance_active' => true,
	),
	'deployment_maintenance_active',
	FailureReason::PREFLIGHT_MAINTENANCE_ACTIVE
);
$check(
	'chained ReasonedFailure is resolved by reason_of',
	array(
		'preflight_failure' => new RuntimeException( 'outer wrapper', 0, new ReasonedFailure( 'inner', 'preflight_maintenance_active' ) ),
	),
	'preflight_failed',
	FailureReason::PREFLIGHT_MAINTENANCE_ACTIVE
);
$check(
	'custody throw inside initial preflight maps to archive_integrity_failed',
	array(
		'preflight_failure' => new ReasonedFailure( 'Prepared archive changed before use.', 'archive_custody_changed', 'identity' ),
	),
	'archive_integrity_failed',
	FailureReason::ARCHIVE_CUSTODY_CHANGED,
	'identity'
);
$check(
	'wrapped custody throw inside locked preflight maps to archive_integrity_failed',
	array(
		'locked_preflight_failure' => new RuntimeException( 'wrapped custody', 0, new ReasonedFailure( 'Prepared archive changed before use.', 'archive_custody_changed', 'digest' ) ),
	),
	'archive_integrity_failed',
	FailureReason::ARCHIVE_CUSTODY_CHANGED,
	'digest'
);
$check(
	'identifier mismatch',
	array(
		'operation'            => 'install',
		'expected_identifier'  => 'demo/demo.php',
		'installed_identifier' => 'demo/other.php',
	),
	'persistence_uncertain',
	FailureReason::IDENTIFIER_MISMATCH
);
$check(
	'adoption refused',
	array(
		'operation' => 'install',
		'adopt'     => false,
	),
	'persistence_uncertain',
	FailureReason::ADOPT_FAILED
);
$check( 'selected commit differs from the resolved ref', array( 'selected_commit' => str_repeat( 'b', 40 ) ), 'provider_failed', FailureReason::REF_MISMATCH );

// Lock and preflight reasons reach the record through the runner; a plain failure stays reason-less.
$check( 'held lock', array( 'lock_failure' => new ReasonedFailure( 'Mutation lock is held.', 'lock_held' ) ), 'lock_unavailable', FailureReason::LOCK_HELD );
$check( 'maintenance preflight', array( 'preflight_failure' => new ReasonedFailure( 'private text', 'preflight_maintenance_active' ) ), 'preflight_failed', FailureReason::PREFLIGHT_MAINTENANCE_ACTIVE );
$check( 'unsafe detail on a reasoned failure', array( 'preflight_failure' => new ReasonedFailure( 'private text', 'preflight_maintenance_active', '/var/www/private' ) ), 'preflight_failed', FailureReason::PREFLIGHT_MAINTENANCE_ACTIVE );
[$outcome, $record] = RAN_WP_Branch_Updater_ReasonFixtures::run( array( 'preflight_failure' => new RuntimeException( 'plain failure with /var/www/private' ) ) );
$assert( 'preflight_failed' === $outcome && null === $record, 'a plain RuntimeException keeps its outcome and records no reason or message' );
[$outcome, $record] = RAN_WP_Branch_Updater_ReasonFixtures::run( array( 'lock_failure' => new RuntimeException( 'plain lock failure' ) ) );
$assert( 'lock_unavailable' === $outcome && null === $record, 'a plain lock RuntimeException keeps its outcome and records no reason' );

// Archive validation causes through the real RAN_WP_Branch_Updater_ReasonZipSource and ArchiveValidator.
$root = __DIR__ . '/build/failure-reasons-' . bin2hex( random_bytes( 4 ) );
// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- This standalone fixture owns its isolated temporary directory.
if ( ! mkdir( $root, 0700, true ) ) {
	throw new RuntimeException( 'Cannot create failure reason fixture directory.' );
}
$sequence            = 0;
$make_zip            = static function ( array $entries ) use ( $root, &$sequence ): string {
	$path = sprintf( '%s/fixture-%03d.zip', $root, ++$sequence );
	$zip  = new ZipArchive();
	if ( true !== $zip->open( $path, ZipArchive::CREATE | ZipArchive::OVERWRITE ) ) {
		throw new RuntimeException( 'Cannot create fixture ZIP.' );
	}
	foreach ( $entries as $name => $contents ) {
		if ( str_ends_with( (string) $name, '/' ) ? ! $zip->addEmptyDir( (string) $name ) : ! $zip->addFromString( (string) $name, (string) $contents ) ) {
			throw new RuntimeException( 'Cannot add fixture ZIP entry.' );
		}
	}
	$zip->close();
	return $path;
};
$plugin_source       = static fn( string $headers = "Plugin Name: Demo\nVersion: 1.2.3" ): string => "<?php\n/*\n{$headers}\n*/\n";
$style               = static fn( string $headers = "Theme Name: Demo\nVersion: 1.2.3" ): string => "/*\n{$headers}\n*/\n";
$via_zip             = static function ( string $archive, array $options = array(), int $limit = 10485760, ?GitHubFixtureProvider $provider = null ) use ( $root ): array {
	$provider ??= new GitHubFixtureProvider( $archive, 'abc123' );
	return RAN_WP_Branch_Updater_ReasonFixtures::run(
		array_merge(
			array(
				'operation'    => 'install',
				'subdirectory' => 'demo',
				'archives'     => new RAN_WP_Branch_Updater_ReasonZipSource( $provider, $root . '/custody', $limit ),
			),
			$options
		)
	);
};
$case                = static fn( array $entries, FailureReason $reason, ?string $detail = null, string $kind = 'zip', array $options = array() ): array => array(
	'entries' => $entries,
	'reason'  => $reason,
	'detail'  => $detail,
	'kind'    => $kind,
	'options' => $options,
);
$zip_cases           = array(
	'not a zip'                  => $case( array(), FailureReason::ZIP_INVALID, null, 'raw' ),
	'unsafe path'                => $case( array( 'repository/../demo/demo.php' => $plugin_source() ), FailureReason::PATH_UNSAFE, 'path_dot_segment' ),
	'case collision'             => $case(
		array(
			'repository/demo/Demo.php' => $plugin_source(),
			'repository/demo/demo.PHP' => $plugin_source(),
		),
		FailureReason::PATH_COLLISION,
	),
	'two roots'                  => $case(
		array(
			'one/demo/demo.php' => $plugin_source(),
			'two/demo/demo.php' => $plugin_source(),
		),
		FailureReason::LAYOUT_INVALID,
	),
	'missing subdirectory'       => $case( array( 'repository/other/demo.php' => $plugin_source() ), FailureReason::SUBDIRECTORY_MISSING ),
	'missing package directory'  => $case( array( 'repository/' => '' ), FailureReason::PACKAGE_DIR_MISSING, null, 'zip', array( 'subdirectory' => null ) ),
	'no plugin header'           => $case( array( 'repository/demo/demo.php' => "<?php\n" ), FailureReason::PLUGIN_MISSING ),
	'plugin missing plain css'   => $case( array( 'repository/demo/style.css' => "body { color: #000; }\n" ), FailureReason::PLUGIN_MISSING ),
	'plugin got theme'           => $case( array( 'repository/demo/style.css' => $style() ), FailureReason::PACKAGE_TYPE_MISMATCH ),
	'two plugins'                => $case(
		array(
			'repository/demo/one.php' => $plugin_source(),
			'repository/demo/two.php' => $plugin_source(),
		),
		FailureReason::MULTIPLE_PLUGINS,
	),
	'unreadable plugin name'     => $case( array( 'repository/demo/demo.php' => $plugin_source( 'Plugin Name: ' . str_repeat( 'a', 501 ) ) ), FailureReason::HEADER_UNREADABLE, 'Plugin Name' ),
	'missing version'            => $case( array( 'repository/demo/demo.php' => $plugin_source( 'Plugin Name: Demo' ) ), FailureReason::VERSION_MISSING, 'Version' ),
	'invalid version'            => $case( array( 'repository/demo/demo.php' => $plugin_source( "Plugin Name: Demo\nVersion: not a version" ) ), FailureReason::VERSION_INVALID, 'Version' ),
	'oversized version'          => $case( array( 'repository/demo/demo.php' => $plugin_source( "Plugin Name: Demo\nVersion: " . str_repeat( '1', 501 ) ) ), FailureReason::VERSION_INVALID, 'Version' ),
	'invalid requires php'       => $case( array( 'repository/demo/demo.php' => $plugin_source( "Plugin Name: Demo\nVersion: 1.2.3\nRequires PHP: abc" ) ), FailureReason::COMPAT_INVALID, 'Requires PHP' ),
	'invalid requires wordpress' => $case( array( 'repository/demo/demo.php' => $plugin_source( "Plugin Name: Demo\nVersion: 1.2.3\nRequires at least: abc" ) ), FailureReason::COMPAT_INVALID, 'Requires at least' ),
	'requires newer php'         => $case( array( 'repository/demo/demo.php' => $plugin_source( "Plugin Name: Demo\nVersion: 1.2.3\nRequires PHP: 99.0" ) ), FailureReason::REQUIRES_NEWER_PHP, 'Requires PHP' ),
	'requires newer wordpress'   => $case( array( 'repository/demo/demo.php' => $plugin_source( "Plugin Name: Demo\nVersion: 1.2.3\nRequires at least: 99.0" ) ), FailureReason::REQUIRES_NEWER_WP, 'Requires at least' ),
	'theme without style'        => $case( array( 'repository/demo/index.php' => '<?php' ), FailureReason::THEME_MISSING, null, 'zip', array( 'package_type' => 'theme' ) ),
	'theme got plugin'           => $case( array( 'repository/demo/demo.php' => $plugin_source() ), FailureReason::PACKAGE_TYPE_MISMATCH, null, 'zip', array( 'package_type' => 'theme' ) ),
	'theme got plugin plain css' => $case(
		array(
			'repository/demo/demo.php'  => $plugin_source(),
			'repository/demo/style.css' => "body { color: #000; }\n",
		),
		FailureReason::PACKAGE_TYPE_MISMATCH,
		null,
		'zip',
		array( 'package_type' => 'theme' ),
	),
	'theme without a name'       => $case( array( 'repository/demo/style.css' => $style( 'Version: 1.2.3' ) ), FailureReason::HEADER_MISSING, 'Theme Name', 'zip', array( 'package_type' => 'theme' ) ),
	'update identity mismatch'   => $case(
		array( 'repository/demo/demo.php' => $plugin_source() ),
		FailureReason::IDENTITY_MISMATCH,
		null,
		'zip',
		array(
			'operation'           => 'update',
			'declared_identifier' => 'demo/expected.php',
		),
	),
	'renamed plugin main file'   => $case(
		array( 'repository/demo/renamed.php' => $plugin_source() ),
		FailureReason::IDENTITY_MISMATCH,
		null,
		'zip',
		array(
			'operation'           => 'update',
			'declared_identifier' => 'demo/demo.php',
		),
	),
);
$previous_wp_version = $GLOBALS['wp_version'] ?? null;
// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Standalone CLI fixture models the WordPress runtime version global.
$GLOBALS['wp_version'] = '6.5';
try {
	foreach ( $zip_cases as $label => $row ) {
		$archive = 'raw' === $row['kind'] ? $root . '/not-a-zip.zip' : $make_zip( $row['entries'] );
		if ( 'raw' === $row['kind'] ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write a deliberately invalid fixture archive in this isolated temporary directory.
			file_put_contents( $archive, 'this is not a zip archive' );
		}
		[$outcome, $record, $journal] = $via_zip( $archive, $row['options'] );
		$assert( 'archive_integrity_failed' === $outcome && array( 'archive_integrity_failed' ) === $journal->finished, $label . ': the outcome code stays archive_integrity_failed' );
		$assert( null !== $record && $row['reason'] === $record->reason && $row['detail'] === $record->detail, $label . ': reason ' . $row['reason']->value . ' and its closed detail are recorded' );
	}
	// Issue #162: Unparseable/missing runtime WordPress version maps to compat_invalid, not requires_newer_wp.
	// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Standalone CLI fixture clears the runtime version global to verify compat_invalid.
	$GLOBALS['wp_version'] = '';
	[, $record]            = $via_zip( $make_zip( array( 'repository/demo/demo.php' => $plugin_source( "Plugin Name: Demo\nVersion: 1.2.3\nRequires at least: 6.5" ) ) ) );
	$assert( null !== $record && FailureReason::COMPAT_INVALID === $record->reason && 'Requires at least' === $record->detail, 'unparseable runtime WordPress version records compat_invalid rather than requires_newer_wp' );
} finally {
	if ( null === $previous_wp_version ) {
		unset( $GLOBALS['wp_version'] );
	} else {
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore the standalone CLI fixture global cleanly.
		$GLOBALS['wp_version'] = $previous_wp_version;
	}
}
$zip = new ZipArchive();
$zip->open( $root . '/many.zip', ZipArchive::CREATE | ZipArchive::OVERWRITE );
for ( $entry = 0; $entry <= 10000; ++$entry ) {
	$zip->addFromString( 'repository/demo/f' . $entry . '.txt', '' );
}
$zip->close();
[, $record] = $via_zip( $root . '/many.zip' );
$assert( null !== $record && FailureReason::ENTRY_LIMIT === $record->reason, 'entry limit: reason entry_limit is recorded' );
[, $record] = $via_zip( $make_zip( array( 'repository/demo/demo.php' => $plugin_source() . str_repeat( ' ', 200000 ) ) ), array(), 3000 );
$assert( null !== $record && FailureReason::EXPANDED_TOO_LARGE === $record->reason && 'entry_compression_ratio' === $record->detail, 'expanded limit: reason expanded_too_large carries entry_compression_ratio detail' );
[, $record] = $via_zip( $make_zip( array( 'repository/demo/demo.php' => $plugin_source() ) ), array(), 10 );
$assert( null !== $record && FailureReason::ARCHIVE_PREPARE_FAILED === $record->reason && null === $record->detail, 'a non-validator archive failure is archive_prepare_failed without its message' );
$oversized_source             = new class( $root . '/custody' ) implements AdmittedArchiveSource {
	public function __construct( private string $directory ) {}
	public function prepare( BranchDeploymentDeclaration $deployment, ?array $baseline ): AdmittedBranchArtifact {
		unset( $baseline );
		$offer = new \RAN\WPBranchUpdater\V1\Archive\ArchiveOffer(
			'fixture',
			$deployment->repository_id,
			'abc123',
			static function ( string $destination, int $max ): void {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write one byte past the limit into the staged fixture file.
				file_put_contents( $destination, str_repeat( 'X', $max + 1 ) );
			},
			static function (): void {}
		);
		try {
			return PreparedArchive::download_and_validate( $offer, $deployment, $this->directory, 64 );
		} catch ( RuntimeException $failure ) {
			$cause = ReasonedFailure::find( $failure );
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Closed archive reasons are recorded as data.
			throw new AdmittedBranchStageFailure( 'archive_integrity_failed', $cause->reason ?? FailureReason::ARCHIVE_PREPARE_FAILED->value, $cause?->detail );
		}
	}
	public function verify_current_head(): void {}
};
[$oversized_outcome, $record] = RAN_WP_Branch_Updater_ReasonFixtures::run(
	array(
		'operation'    => 'install',
		'subdirectory' => 'demo',
		'archives'     => $oversized_source,
	)
);
$assert( 'archive_integrity_failed' === $oversized_outcome && null !== $record && FailureReason::COMPRESSED_TOO_LARGE === $record->reason && null === $record->detail, 'oversized download through PreparedArchive records compressed_too_large' );

// Every numeric validator cause maps to its expected reason, and the table covers every CODE_* constant.
$expected_reasons  = array(
	'CODE_ZIP_UNAVAILABLE'           => FailureReason::ZIP_UNAVAILABLE,
	'CODE_ZIP_INVALID'               => FailureReason::ZIP_INVALID,
	'CODE_ENTRY_LIMIT'               => FailureReason::ENTRY_LIMIT,
	'CODE_ENTRY_INVALID'             => FailureReason::ENTRY_INVALID,
	'CODE_PATH_UNSAFE'               => FailureReason::PATH_UNSAFE,
	'CODE_PATH_COLLISION'            => FailureReason::PATH_COLLISION,
	'CODE_LAYOUT_INVALID'            => FailureReason::LAYOUT_INVALID,
	'CODE_ENTRY_UNSUPPORTED'         => FailureReason::ENTRY_UNSUPPORTED,
	'CODE_ENTRY_ENCRYPTED'           => FailureReason::ENTRY_ENCRYPTED,
	'CODE_COMPRESSED_TOO_LARGE'      => FailureReason::COMPRESSED_TOO_LARGE,
	'CODE_ARCHIVE_INTEGRITY'         => FailureReason::ARCHIVE_CORRUPT,
	'CODE_SUBDIRECTORY_MISSING'      => FailureReason::SUBDIRECTORY_MISSING,
	'CODE_PACKAGE_IDENTITY'          => FailureReason::IDENTITY_MISMATCH,
	'CODE_HEADER_UNREADABLE'         => FailureReason::HEADER_UNREADABLE,
	'CODE_VERSION_INVALID'           => FailureReason::VERSION_INVALID,
	'CODE_COMPATIBILITY_INVALID'     => FailureReason::COMPAT_INVALID,
	'CODE_REQUIRES_NEWER_PHP'        => FailureReason::REQUIRES_NEWER_PHP,
	'CODE_REQUIRES_NEWER_WP'         => FailureReason::REQUIRES_NEWER_WP,
	'CODE_EXPANDED_TOO_LARGE'        => FailureReason::EXPANDED_TOO_LARGE,
	'CODE_PLUGIN_MISSING'            => FailureReason::PLUGIN_MISSING,
	'CODE_THEME_MISSING'             => FailureReason::THEME_MISSING,
	'CODE_MULTIPLE_PLUGINS'          => FailureReason::MULTIPLE_PLUGINS,
	'CODE_HEADER_MISSING'            => FailureReason::HEADER_MISSING,
	'CODE_VERSION_MISSING'           => FailureReason::VERSION_MISSING,
	'CODE_MULTIPLE_ROOTS'            => FailureReason::LAYOUT_INVALID,
	'CODE_PACKAGE_DIRECTORY_MISSING' => FailureReason::PACKAGE_DIR_MISSING,
	'CODE_THEME_IDENTITY_MISMATCH'   => FailureReason::IDENTITY_MISMATCH,
	'CODE_FILE_PARENT_COLLISION'     => FailureReason::PATH_COLLISION,
	'CODE_PACKAGE_TYPE_MISMATCH'     => FailureReason::PACKAGE_TYPE_MISMATCH,
);
$validator_failure = new ReflectionMethod( ArchiveValidator::class, 'fail' );
$validator_codes   = array_filter( ( new ReflectionClass( ArchiveValidator::class ) )->getConstants(), static fn( string $name ): bool => str_starts_with( $name, 'CODE_' ), ARRAY_FILTER_USE_KEY );
$assert( array_keys( $validator_codes ) === array_keys( $expected_reasons ), 'the expected-reason table covers exactly every validator CODE_ constant' );
foreach ( $validator_codes as $name => $code ) {
	try {
		$validator_failure->invoke( new ArchiveValidator(), $code, 'The fixed message.' );
		$assert( false, 'fail() returned for ' . $name );
	} catch ( ReasonedFailure $failure ) {
		$assert( $code === $failure->getCode() && 'The fixed message.' === $failure->getMessage(), $name . ' keeps its code and message' );
		$assert( $expected_reasons[ $name ]->value === $failure->reason, $name . ' maps to ' . $expected_reasons[ $name ]->value );
	}
}

// Class C: a failing cleanup beside another cause or verified deployed keeps the primary outcome and records cleanup_failed.
$cleanup = new RuntimeException( 'cleanup failed at /var/www/private https://user:secret@example.test <script> ' . hash( 'sha256', 'x' ) );
$both    = static function ( string $label, array $options, string $outcome, FailureReason $reason, ?string $detail ) use ( $assert, $cleanup ): void {
	$aware                      = new RAN_WP_Branch_Updater_ReasonAwareJournal();
	[$actual, $record, $legacy] = RAN_WP_Branch_Updater_ReasonFixtures::run( array_merge( array( 'cleanup_failure' => $cleanup ), $options ) );
	$assert( $outcome === $actual && array( $outcome ) === $legacy->finished, $label . ': the primary outcome (' . $outcome . ') is preserved, got ' . $actual );
	$assert( null !== $record && $reason === $record->reason && $detail === $record->detail && null === $record->primary_outcome && $record->cleanup_failed, $label . ': the primary reason ' . $reason->value . ' and cleanup_failed are recorded without overwriting the outcome' );
	RAN_WP_Branch_Updater_ReasonFixtures::run(
		array_merge(
			array(
				'cleanup_failure' => $cleanup,
				'journal'         => $aware,
			),
			$options
		)
	);
	$assert( 1 === count( $aware->reasoned ) && $outcome === $aware->reasoned[0][0] && $reason === $aware->reasoned[0][1]->reason && $aware->reasoned[0][1]->cleanup_failed && null === $aware->reasoned[0][1]->primary_outcome, $label . ': a reason-aware journal receives the preserved outcome and cleanup_failed record' );
};
$both( 'cleanup after a reasoned stage failure', array( 'preflight_failure' => new ReasonedFailure( 'private text', 'preflight_maintenance_active' ) ), 'preflight_failed', FailureReason::PREFLIGHT_MAINTENANCE_ACTIVE, null );
$both( 'cleanup after a plain stage failure', array( 'preflight_failure' => new RuntimeException( 'plain' ) ), 'preflight_failed', FailureReason::CLEANUP_ALSO_FAILED, null );
$both( 'cleanup after a held lock', array( 'lock_failure' => new ReasonedFailure( 'held', 'lock_held' ) ), 'lock_unavailable', FailureReason::LOCK_HELD, null );
$both( 'cleanup after a core failure', array( 'result' => CorePackageExecutionResult::failed( CorePackageExecutionFailure::WORDPRESS_FAILED, 'copy_failed' ) ), 'upgrader_failed', FailureReason::CORE_WORDPRESS_FAILED, 'copy_failed' );
$both( 'cleanup after a successful deployment', array(), 'deployed', FailureReason::CLEANUP_ALSO_FAILED, null );
$both( 'cleanup after a pre-fence policy failure', array( 'selected_commit' => str_repeat( 'b', 40 ) ), 'provider_failed', FailureReason::REF_MISMATCH, null );
// Issue #169: preparation-time cleanup_also_failed wrapper preserves the chained primary cause and sets cleanup_failed.
foreach ( array(
	'custody change + failed cleanup' => array(
		new ReasonedFailure( 'Rejected archive replacement could not be cleaned safely.', 'cleanup_also_failed', null, 0, new ReasonedFailure( 'Prepared archive changed before use.', 'archive_custody_changed', 'identity' ) ),
		'archive_integrity_failed',
		FailureReason::ARCHIVE_CUSTODY_CHANGED,
		'identity',
	),
	'zip invalid + failed cleanup'    => array(
		new ReasonedFailure( 'Rejected archive could not be cleaned safely.', 'cleanup_also_failed', null, 0, new ReasonedFailure( 'Invalid archive.', 'zip_invalid' ) ),
		'preflight_failed',
		FailureReason::ZIP_INVALID,
		null,
	),
	'prepare failed + failed cleanup' => array(
		new ReasonedFailure( 'Rejected archive could not be cleaned safely.', 'cleanup_also_failed', null, 0, new ReasonedFailure( 'Cannot create private archive file.', 'archive_prepare_failed' ) ),
		'preflight_failed',
		FailureReason::ARCHIVE_PREPARE_FAILED,
		null,
	),
	'plain failure + failed cleanup'  => array(
		new ReasonedFailure( 'Rejected archive could not be cleaned safely.', 'cleanup_also_failed', null, 0, new RuntimeException( 'Archive file identity or size is invalid.' ) ),
		'preflight_failed',
		FailureReason::CLEANUP_ALSO_FAILED,
		null,
	),
) as $label => [$prepare_failure, $expected_outcome, $expected_reason, $expected_detail] ) {
	[$actual_outcome, $actual_record] = RAN_WP_Branch_Updater_ReasonFixtures::run( array( 'prepare_failure' => $prepare_failure ) );
	$assert(
		$expected_outcome === $actual_outcome
			&& null !== $actual_record
			&& $expected_reason === $actual_record->reason
			&& $expected_detail === $actual_record->detail
			&& null === $actual_record->primary_outcome
			&& $actual_record->cleanup_failed,
		$label . ': preparation cleanup wrapper must preserve primary outcome/reason/detail and flag cleanup_failed'
	);
}
[$actual, $record, $journal, , $thrown] = RAN_WP_Branch_Updater_ReasonFixtures::run(
	array(
		'cleanup_failure' => $cleanup,
		'lock_failure'    => new BranchDeploymentLockReleaseFailure( 'release' ),
	)
);
$assert( 'thrown' === $actual && array() === $journal->finished && $thrown instanceof BranchDeploymentLockReleaseFailure, 'an ambiguous failure still escapes when cleanup also fails' );
$assert( null !== $record && FailureReason::LOCK_RELEASE === $record->reason && $record->cleanup_failed, 'the ambiguous cause and the cleanup failure are both recorded' );
$dump = null === $record ? '' : $record->reason->value . '|' . $record->detail . '|' . $record->primary_outcome;
$assert( ! str_contains( $dump, 'private' ) && ! str_contains( $dump, 'var/www' ) && ! str_contains( $dump, 'secret' ) && ! str_contains( $dump, '<script>' ), 'the cleanup failure message never enters the record' );

// A fenced failure with a failing cleanup keeps interrupted and records cleanup_failed.
[$actual, $record] = RAN_WP_Branch_Updater_ReasonFixtures::run(
	array(
		'cleanup_failure' => $cleanup,
		'execute_failure' => new RuntimeException( 'private execution text' ),
	)
);
$assert( 'interrupted' === $actual && null !== $record && null === $record->primary_outcome && FailureReason::CLEANUP_ALSO_FAILED === $record->reason && $record->cleanup_failed, 'a fenced failure with a failing cleanup keeps interrupted and flags cleanup_failed' );

// A prepared archive whose custody breaks fails both the check and its cleanup: the custody outcome and cause are kept.
// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- This test-only fault-injection double shares one standalone behavioral proof.
final class RAN_WP_Branch_Updater_ReasonTamperingArchives implements AdmittedArchiveSource {
	public function __construct( private RAN_WP_Branch_Updater_ReasonZipSource $source ) {}
	public function prepare( BranchDeploymentDeclaration $deployment, ?array $baseline ): AdmittedBranchArtifact {
		$artifact = $this->source->prepare( $deployment, $baseline );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Break the prepared archive's custody identity for the proof.
		chmod( ( new ReflectionProperty( $artifact, 'path' ) )->getValue( $artifact ), 0644 );
		return $artifact;
	}
	public function verify_current_head(): void {
		$this->source->verify_current_head();
	}
}
$tampered                    = $make_zip( array( 'repository/demo/demo.php' => $plugin_source() ) );
[$actual, $record, $journal] = RAN_WP_Branch_Updater_ReasonFixtures::run(
	array(
		'operation'    => 'install',
		'subdirectory' => 'demo',
		'archives'     => new RAN_WP_Branch_Updater_ReasonTamperingArchives( new RAN_WP_Branch_Updater_ReasonZipSource( new GitHubFixtureProvider( $tampered, 'abc123' ), $root . '/custody' ) ),
	)
);
$assert( 'archive_integrity_failed' === $actual && array( 'archive_integrity_failed' ) === $journal->finished, 'broken custody keeps the primary archive_integrity_failed outcome when cleanup also fails' );
$assert( null !== $record && FailureReason::ARCHIVE_CUSTODY_CHANGED === $record->reason && 'identity' === $record->detail && null === $record->primary_outcome && $record->cleanup_failed, 'broken custody records the custody cause, its closed detail and cleanup_failed' );

// A post-deploy PreparedArchive::cleanup() custody failure keeps deployed and preserves the specific custody ReasonedFailure.
$post_deploy_tamper = new class() implements AdmittedPackageExecutor {
	public function preflight( BranchDeploymentDeclaration $deployment, AdmittedBranchArtifact $artifact ): void {}
	public function execute( BranchDeploymentDeclaration $deployment, ?array $baseline, AdmittedBranchArtifact $artifact ): CorePackageExecutionResult {
		if ( $artifact instanceof PreparedArchive ) {
			$archive_path = ( new ReflectionProperty( $artifact, 'path' ) )->getValue( $artifact );
			if ( is_string( $archive_path ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Rewrite bytes in place during execution to prove post-deploy cleanup custody failure.
				file_put_contents( $archive_path, str_repeat( 'x', (int) filesize( $archive_path ) ) );
			}
		}
		return CorePackageExecutionResult::succeeded();
	}
};
$post_deploy_zip    = $make_zip( array( 'repository/demo/demo.php' => $plugin_source() ) );
$post_deploy_aware  = new RAN_WP_Branch_Updater_ReasonAwareJournal();
[$actual, $record]  = RAN_WP_Branch_Updater_ReasonFixtures::run(
	array(
		'operation'    => 'install',
		'subdirectory' => 'demo',
		'journal'      => $post_deploy_aware,
		'archives'     => new RAN_WP_Branch_Updater_ReasonZipSource( new GitHubFixtureProvider( $post_deploy_zip, 'abc123' ), $root . '/custody' ),
		'executor'     => $post_deploy_tamper,
	)
);
$assert( 'deployed' === $actual && 1 === count( $post_deploy_aware->reasoned ) && 'deployed' === $post_deploy_aware->reasoned[0][0], 'post-deploy custody cleanup failure keeps deployed' );
$assert( null !== $record && FailureReason::ARCHIVE_CUSTODY_CHANGED === $record->reason && 'digest' === $record->detail && null === $record->primary_outcome && $record->cleanup_failed, 'post-deploy custody cleanup failure preserves the specific custody ReasonedFailure and flags cleanup_failed' );
$assert( $record === $post_deploy_aware->reasoned[0][1], 'reason-aware journal receives the preserved custody cleanup reason on deployed' );

// Ambiguous durability failures still escape, expose closed reason()/as_reason() without leaking text, and populate last_reason().
$hostile_previous = new RuntimeException( 'previous https://user:ghp_secret1234567890@example.test /var/www/private <script> ' . hash( 'sha256', 'prev' ) );
$hostile_message  = 'message https://user:ghp_token1234567890@example.test /etc/passwd <b> ' . hash( 'sha256', 'msg' );
$ambiguous        = array(
	'lock storage' => array( new BranchDeploymentLockStorageFailure( $hostile_message, 0, $hostile_previous ), FailureReason::LOCK_STORAGE ),
	'lock release' => array( new BranchDeploymentLockReleaseFailure( $hostile_message, 0, $hostile_previous ), FailureReason::LOCK_RELEASE ),
	'journal'      => array( new BranchDeploymentJournalFailure( $hostile_message, 0, $hostile_previous ), FailureReason::JOURNAL_UNCERTAIN ),
	'durability'   => array( new AdmittedBranchDurabilityFailure( $hostile_message, $hostile_previous ), FailureReason::DURABILITY_UNCERTAIN ),
);
foreach ( $ambiguous as $label => [$thrown_failure, $expected_reason] ) {
	$direct_reason = $thrown_failure->reason();
	$direct_record = $thrown_failure->as_reason();
	$assert( $expected_reason === $direct_reason, $label . ': escaping failure exposes its closed reason()' );
	$assert( $expected_reason === $direct_record->reason && null === $direct_record->detail && null === $direct_record->primary_outcome && ! $direct_record->cleanup_failed, $label . ': as_reason() exposes only the closed reason without message or previous text' );
	[$outcome, $record, $journal, , $thrown] = RAN_WP_Branch_Updater_ReasonFixtures::run( array( 'lock_failure' => $thrown_failure ) );
	$assert( 'thrown' === $outcome && $thrown === $thrown_failure && array() === $journal->finished, $label . ': the ambiguous failure still escapes and nothing is finished' );
	$assert( null !== $record && $expected_reason === $record->reason && null === $record->detail && null === $record->primary_outcome && ! $record->cleanup_failed, $label . ': last_reason names the ambiguous cause without its message or previous cause' );
	$serialized = $direct_reason->value . '|' . $direct_record->detail . '|' . ( null === $record ? '' : $record->reason->value . '|' . $record->detail );
	$assert( ! str_contains( $serialized, 'ghp_' ) && ! str_contains( $serialized, 'example.test' ) && ! str_contains( $serialized, '/etc/passwd' ) && ! str_contains( $serialized, '/var/www' ) && ! str_contains( $serialized, '<script>' ), $label . ': neither message nor previous text leaks into reason or detail' );
}

// A terminal journal write that fails ambiguously still exposes its cause, on both finish paths.
[$outcome, $record, , , $thrown] = RAN_WP_Branch_Updater_ReasonFixtures::run( array( 'journal' => new RAN_WP_Branch_Updater_ReasonFailingJournal() ) );
$assert( 'thrown' === $outcome && $thrown instanceof BranchDeploymentJournalFailure && null !== $record && FailureReason::JOURNAL_UNCERTAIN === $record->reason, 'a terminal finish() journal failure is recorded and still escapes' );
[$outcome, $record, , , $thrown] = RAN_WP_Branch_Updater_ReasonFixtures::run(
	array(
		'journal'         => new RAN_WP_Branch_Updater_ReasonAwareFailingJournal(),
		'prepare_failure' => new ReasonedFailure( 'x', 'zip_invalid' ),
	)
);
$assert( 'thrown' === $outcome && $thrown instanceof AdmittedBranchDurabilityFailure && null !== $record && FailureReason::DURABILITY_UNCERTAIN === $record->reason && null === $record->detail, 'a terminal finish_with_reason() durability failure is recorded and still escapes' );

// A non-ambiguous terminal journal failure leaves the run's own reason in place.
$wordpress_failed                = CorePackageExecutionResult::failed( CorePackageExecutionFailure::WORDPRESS_FAILED, 'incompatible_archive' );
[$outcome, $record, , , $thrown] = RAN_WP_Branch_Updater_ReasonFixtures::run(
	array(
		'journal' => new RAN_WP_Branch_Updater_ReasonPlainFailingJournal(),
		'result'  => $wordpress_failed,
	)
);
$assert( 'thrown' === $outcome && $thrown instanceof RuntimeException && null !== $record && FailureReason::CORE_WORDPRESS_FAILED === $record->reason, 'a plain terminal journal failure keeps the run reason' );

// A durability failure whose cleanup also fails records both, and the failure still escapes.
[$outcome, $record, , , $thrown] = RAN_WP_Branch_Updater_ReasonFixtures::run(
	array(
		'lock_failure'    => new AdmittedBranchDurabilityFailure( 'private durability text' ),
		'cleanup_failure' => new RuntimeException( 'private cleanup text' ),
	)
);
$assert( 'thrown' === $outcome && $thrown instanceof AdmittedBranchDurabilityFailure && null !== $record && FailureReason::DURABILITY_UNCERTAIN === $record->reason && $record->cleanup_failed, 'a durability failure with a failing cleanup records the cause and the cleanup failure' );

// Handles of one admitted updater: only the handle whose call actually ran has a reason.
$admitted_updater = static function ( ?string $expected_head = 'abc123' ) use ( $wordpress_failed ): BranchUpdater {
	$o = array();
	return BranchUpdater::for_admitted_attempt(
		new BranchDeploymentDeclaration( 'reason-handles', 'plugin', 'demo', 'acme/demo', 'fixture-1', 'main', $expected_head, 'update', null, 'demo/demo.php' ),
		new RAN_WP_Branch_Updater_ReasonJournal(),
		new RAN_WP_Branch_Updater_ReasonArchives( new RAN_WP_Branch_Updater_ReasonArtifact(), null ),
		new RAN_WP_Branch_Updater_ReasonTarget( RAN_WP_Branch_Updater_ReasonFixtures::BASELINE, $o ),
		new RAN_WP_Branch_Updater_ReasonExecutor( $wordpress_failed, null, null ),
		new RAN_WP_Branch_Updater_ReasonLock( null )
	);
};
$admitted_shared  = $admitted_updater();
$admitted_a       = $admitted_shared->plugin( 'acme/demo', 'fixture-1', 'main', package_slug: 'demo' );
$admitted_b       = $admitted_shared->plugin( 'acme/demo', 'fixture-1', 'main', package_slug: 'demo' );
$admitted_a->deploy();
$a_reason = $admitted_a->last_reason();
$assert( null !== $a_reason && FailureReason::CORE_WORDPRESS_FAILED === $a_reason->reason && null === $admitted_b->last_reason(), 'an admitted handle that never ran has no reason' );
try {
	$admitted_b->deploy();
	$assert( false, 'a consumed admitted runner must refuse another handle' );
} catch ( RuntimeException ) {
	$assert( null === $admitted_b->last_reason(), 'a refused admitted deploy() does not inherit another handle\'s reason' );
}
$assert( $admitted_a->last_reason() === $a_reason, 'the refused call did not change the first handle' );
try {
	$admitted_a->deploy();
	$assert( false, 'a consumed admitted runner must refuse a reused handle' );
} catch ( RuntimeException ) {
	$assert( null === $admitted_a->last_reason(), 'a reused handle drops the reason of the call that no longer applies' );
}
$admitted_c = $admitted_updater()->plugin( 'acme/demo', 'fixture-1', 'main', package_slug: 'demo' );
$admitted_c->deploy();
$assert( null !== $admitted_c->last_reason(), 'the control handle ran and has a reason' );
try {
	$admitted_c->deploy( 'zzz' );
	$assert( false, 'a mismatched terminal declaration must be rejected' );
} catch ( InvalidArgumentException ) {
	$assert( null === $admitted_c->last_reason(), 'a rejected terminal declaration leaves no stale reason' );
}

$branch_head = $admitted_updater( null )->plugin( 'acme/demo', 'fixture-1', 'main', package_slug: 'demo' );
try {
	$branch_head->deploy( selected_commit: str_repeat( 'a', 40 ) );
	$assert( false, 'a terminal call cannot add rollback intent to an admitted branch-head attempt' );
} catch ( InvalidArgumentException ) {
	$assert( 'upgrader_failed' === $branch_head->deploy(), 'the refused override does not consume the admitted attempt' );
}

// Remove only this fixture's temporary tree.
foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST ) as $entry ) {
	if ( $entry->isDir() ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove only this fixture's empty directories.
		rmdir( $entry->getPathname() );
	} else {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Delete only this fixture's temporary files.
		unlink( $entry->getPathname() );
	}
}
// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove only this fixture's empty root.
rmdir( $root );
$build_dir = __DIR__ . '/build';
if ( is_dir( $build_dir ) ) {
	$build_entries = scandir( $build_dir );
	if ( is_array( $build_entries ) && array() === array_diff( $build_entries, array( '.', '..' ) ) ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove the empty shared fixture build directory once no temporary fixtures remain.
		rmdir( $build_dir );
	}
}

echo "PASS admitted failure reasons\n";
