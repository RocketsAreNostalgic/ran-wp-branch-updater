<?php

declare(strict_types=1);

namespace RAN\WPBranchUpdater\V1\Runtime;

use Closure;
use RAN\UpdaterSupport\V1\PackageDirectory;
use RAN\UpdaterSupport\V1\TargetWorkingCopy;
use RAN\WPBranchUpdater\V1\Archive\PreparedArchive;
use RAN\WPBranchUpdater\V1\Contract\BranchHost;
use RAN\WPBranchUpdater\V1\WordPress\WordPressCorePackageExecutor;
use Throwable;

/**
 * Stateless-per-call synchronous runner for one branch plugin or theme deployment.
 *
 * Owns the security-sensitive sequence: pre-lock policy/baseline/acquisition/preflight/head
 * checks, locked rechecks, unconditional working-copy refusal, mutation fence, direct
 * WordPressCorePackageExecutor invocation, postcondition verification, cleanup, and finish().
 *
 * @phpstan-type TargetSnapshot array{identifier:string,version:string,active:bool}
 * @phpstan-type RunState array{artifact:?PreparedArchive,fenced:bool,cleanup_attempted:bool,cleanup_failed:bool,stage:Outcome,reason:?FailureReason,detail:?string}
 */
final class BranchDeploymentRunner {
	private WordPressCorePackageExecutor $executor;

	/** @param (Closure(BranchTarget): string)|null $target_directory_resolver */
	public function __construct(
		?WordPressCorePackageExecutor $executor = null,
		private ?string $maintenance_path = null,
		private ?Closure $target_directory_resolver = null
	) {
		$this->executor = $executor ?? new WordPressCorePackageExecutor();
	}

	/**
	 * Run one synchronous branch deployment and settle its terminal outcome through $host->finish().
	 *
	 * @throws BranchFailure When lock storage, lock release, or durability is ambiguous ($ambiguous = true).
	 */
	public function run( BranchTarget $target, BranchHost $host ): Outcome|string {
		$state = array(
			'artifact'          => null,
			'fenced'            => false,
			'cleanup_attempted' => false,
			'cleanup_failed'    => false,
			'stage'             => Outcome::POLICY_BLOCKED,
			'reason'            => null,
			'detail'            => null,
		);
		try {
			$artifact       = $this->prepare_before_lock( $target, $host, $state );
			$state['stage'] = Outcome::LOCK_UNAVAILABLE;
			$outcome        = $host->with_lock(
				function () use ( $target, $host, $artifact, &$state ): Outcome {
					try {
						return $this->execute_locked( $target, $host, $artifact, $state );
					} catch ( Throwable $failure ) {
						$this->capture_reason( $failure, $state );
						throw $failure;
					} finally {
						$this->cleanup_artifact( $artifact, $state );
					}
				}
			);
		} catch ( Throwable $failure ) {
			$outcome = $this->handle_failure( $failure, $state );
		} finally {
			$state['artifact'] = null;
		}
		if ( $state['cleanup_failed'] && null === $state['reason'] ) {
			$state['reason'] = FailureReason::CLEANUP_ALSO_FAILED;
		}
		try {
			$host->finish( $outcome, $state['reason'], $state['detail'], $state['cleanup_failed'] );
		} catch ( Throwable $terminal_failure ) {
			$found = BranchFailure::find( $terminal_failure );
			if ( null !== $found && $found->ambiguous ) {
				throw $state['cleanup_failed'] && ! $found->cleanup_failed ? $found->with_cleanup_failed() : $found;
			}
			throw $terminal_failure;
		}
		return $outcome;
	}

	/** @param RunState $state */
	private function prepare_before_lock( BranchTarget $target, BranchHost $host, array &$state ): PreparedArchive {
		$host->assert_mutation_allowed();
		$baseline          = $host->read_target( 'pre_lock' );
		$state['stage']    = Outcome::ARCHIVE_DOWNLOAD_FAILED;
		$artifact          = $host->acquire_archive();
		$state['artifact'] = $artifact;
		$state['stage']    = Outcome::PREFLIGHT_FAILED;
		if ( null !== $target->selected_commit && ! hash_equals( $target->selected_commit, $artifact->resolved_ref ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed internal message with closed FailureReason and Outcome; never rendered directly.
			throw new BranchFailure( 'Resolved reference does not match selected commit.', FailureReason::REF_MISMATCH, Outcome::PROVIDER_FAILED );
		}
		$this->assert_not_downgrade( $target, $baseline, $artifact );
		$this->executor->preflight( $target, $artifact );
		$host->record_resolved_ref( $artifact->resolved_ref );
		$state['stage'] = Outcome::PROVIDER_FAILED;
		$host->verify_current_head();
		return $artifact;
	}

	/** @param RunState $state */
	private function execute_locked( BranchTarget $target, BranchHost $host, PreparedArchive $artifact, array &$state ): Outcome {
		$state['stage'] = Outcome::POLICY_BLOCKED;
		$baseline       = $host->read_target( 'locked' );
		$this->assert_not_downgrade( $target, $baseline, $artifact );
		$state['stage'] = Outcome::ARCHIVE_INTEGRITY_FAILED;
		$artifact->assert_stat_unchanged();
		$state['stage'] = Outcome::POLICY_BLOCKED;
		if ( $this->is_maintenance_active() ) {
			$state['reason'] = FailureReason::PREFLIGHT_MAINTENANCE_ACTIVE;
			return Outcome::DEPLOYMENT_MAINTENANCE_ACTIVE;
		}
		$host->assert_mutation_allowed();
		$this->executor->preflight( $target, $artifact );
		$target_directory = $this->resolve_target_directory( $target );
		if ( null === $target_directory ) {
			return Outcome::POLICY_BLOCKED;
		}
		if ( TargetWorkingCopy::is_working_copy( $target_directory ) ) {
			$state['reason'] = FailureReason::TARGET_IS_WORKING_COPY;
			return Outcome::POLICY_BLOCKED;
		}
		$host->mark_mutation_started();
		$state['fenced'] = true;
		$result          = match ( array( $target->operation, $target->package_type ) ) {
			array( 'install', 'plugin' ) => $this->executor->install_plugin( $artifact, $target->slug, $target->subdirectory ),
			array( 'install', 'theme' )  => $this->executor->install_theme( $artifact, $target->slug, $target->subdirectory ),
			array( 'update', 'plugin' )  => $this->executor->update_plugin( $artifact, $target->slug, $target->subdirectory, (string) $target->installed_identifier ),
			default                      => $this->executor->update_theme( $artifact, $target->slug, $target->subdirectory, (string) $target->installed_identifier ),
		};
		if ( $this->is_maintenance_active() ) {
			return Outcome::MAINTENANCE_REMAINING;
		}
		if ( $result->is_successful() ) {
			return $this->verify_installed_postconditions( $target, $host, $baseline, $artifact, $state );
		}
		$failure_reason  = $result->get_failure();
		$state['reason'] = $failure_reason;
		$state['detail'] = $result->get_detail();
		return $this->classify_execution_failure( $target, $host, $baseline, $failure_reason, $target_directory, $state );
	}

	/** @param TargetSnapshot|null $baseline */
	private function assert_not_downgrade( BranchTarget $target, ?array $baseline, PreparedArchive $artifact ): void {
		if ( ! $target->allow_downgrade && null !== $baseline && version_compare( $artifact->version, $baseline['version'], '<' ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed internal message with closed Outcome; never rendered directly.
			throw new BranchFailure( 'Downgrade blocked.', null, Outcome::DOWNGRADE_BLOCKED );
		}
	}

	/**
	 * @param TargetSnapshot|null $baseline
	 * @param RunState            $state
	 */
	private function verify_installed_postconditions( BranchTarget $target, BranchHost $host, ?array $baseline, PreparedArchive $artifact, array &$state ): Outcome {
		$installed = $host->read_target( 'installed' );
		if ( null === $installed ) {
			$state['reason'] = FailureReason::BASELINE_UNREADABLE;
			return Outcome::PERSISTENCE_UNCERTAIN;
		}
		if ( null !== $target->expected_identifier && ! hash_equals( $target->expected_identifier, $installed['identifier'] ) ) {
			$state['reason'] = FailureReason::IDENTIFIER_MISMATCH;
			return Outcome::PERSISTENCE_UNCERTAIN;
		}
		if ( ! hash_equals( $artifact->version, $installed['version'] ) ) {
			return Outcome::INSTALLED_VERSION_MISMATCH;
		}
		if ( ( null !== $baseline && $baseline['active'] !== $installed['active'] ) || ( 'install' === $target->operation && $installed['active'] ) ) {
			return Outcome::ACTIVATION_STATE_CHANGED;
		}
		if ( 'install' === $target->operation && ! $host->adopt_managed( $installed['identifier'] ) ) {
			$state['reason'] = FailureReason::ADOPT_FAILED;
			return Outcome::PERSISTENCE_UNCERTAIN;
		}
		return Outcome::DEPLOYED;
	}

	/**
	 * @param TargetSnapshot|null $baseline
	 * @param RunState            $state
	 */
	private function classify_execution_failure(
		BranchTarget $target,
		BranchHost $host,
		?array $baseline,
		FailureReason $failure,
		string $target_directory,
		array &$state
	): Outcome {
		if ( null === $baseline ) {
			if ( 'install' !== $target->operation
				|| ! in_array( $failure, array( FailureReason::CORE_INVALID_REQUEST, FailureReason::CORE_WORDPRESS_REFUSED, FailureReason::CORE_WORDPRESS_FAILED ), true ) ) {
				return Outcome::RESTORATION_UNCERTAIN;
			}
			return self::is_target_positively_absent( $target_directory ) ? Outcome::UPGRADER_FAILED : Outcome::RESTORATION_UNCERTAIN;
		}
		try {
			$current = $host->read_target( 'restored' );
		} catch ( Throwable $read_failure ) {
			$found = BranchFailure::find( $read_failure );
			if ( null !== $found && $found->ambiguous ) {
				throw $found;
			}
			$current = null;
		}
		if ( null === $current
			|| $current['identifier'] !== $baseline['identifier']
			|| $current['version'] !== $baseline['version']
			|| $current['active'] !== $baseline['active'] ) {
			$state['reason'] = null === $current ? FailureReason::BASELINE_UNREADABLE : FailureReason::BASELINE_CHANGED;
			return Outcome::RESTORATION_UNCERTAIN;
		}
		return match ( $failure ) {
			FailureReason::CORE_INVALID_REQUEST,
			FailureReason::CORE_WORDPRESS_RESTORED,
			FailureReason::CORE_WORDPRESS_REFUSED,
			FailureReason::CORE_WORDPRESS_FAILED => Outcome::UPGRADER_FAILED,
			default                              => Outcome::RESTORATION_UNCERTAIN,
		};
	}

	/** @phpstan-impure */
	private function is_maintenance_active(): bool {
		$path = $this->maintenance_path;
		if ( null === $path ) {
			if ( ! defined( 'ABSPATH' ) || '' === trim( ABSPATH ) ) {
				return true;
			}
			$path = rtrim( ABSPATH, '/\\' ) . '/.maintenance';
		}
		clearstatcache( true, $path );
		return file_exists( $path ) || is_link( $path );
	}

	private function resolve_target_directory( BranchTarget $target ): ?string {
		if ( null !== $this->target_directory_resolver ) {
			$resolved = ( $this->target_directory_resolver )( $target );
			return '' === trim( $resolved ) ? null : $resolved;
		}
		if ( 'plugin' === $target->package_type ) {
			return defined( 'WP_PLUGIN_DIR' ) && '' !== trim( WP_PLUGIN_DIR ) ? rtrim( WP_PLUGIN_DIR, '/\\' ) . '/' . $target->slug : null;
		}
		if ( ! function_exists( 'get_theme_root' ) ) {
			return null;
		}
		$root = get_theme_root( $target->installed_identifier ?? $target->slug );
		return '' === trim( $root ) ? null : rtrim( $root, '/\\' ) . '/' . $target->slug;
	}

	/** Positively prove an install target does not exist under an existing, searchable parent directory. */
	private static function is_target_positively_absent( string $raw_target_directory ): bool {
		$target_directory = rtrim( $raw_target_directory, '/\\' );
		if ( '' === trim( $raw_target_directory ) || '' === $target_directory ) {
			return false;
		}
		$parent_directory = dirname( $target_directory );
		$target_name      = basename( $target_directory );
		if ( '' === $parent_directory || $parent_directory === $target_directory || '' === $target_name || '.' === $target_name || '..' === $target_name ) {
			return false;
		}
		clearstatcache( true, $parent_directory );
		clearstatcache( true, $target_directory );
		$resolved_parent = realpath( $parent_directory );
		if ( false === $resolved_parent || ! is_dir( $resolved_parent ) || ( '/' === DIRECTORY_SEPARATOR && ! is_executable( $resolved_parent ) ) ) {
			return false;
		}
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Unreadable or unsearchable install parents must fail closed to restoration_uncertain.
		$entries = @scandir( $resolved_parent, SCANDIR_SORT_NONE );
		if ( ! is_array( $entries ) ) {
			return false;
		}
		foreach ( $entries as $entry ) {
			if ( '.' !== $entry && '..' !== $entry && ( $entry === $target_name || PackageDirectory::names_collide( $entry, $target_name ) ) ) {
				return false;
			}
		}
		$canonical_target = $resolved_parent . DIRECTORY_SEPARATOR . $target_name;
		clearstatcache( true, $canonical_target );
		return ! file_exists( $target_directory ) && ! is_link( $target_directory )
			&& ! file_exists( $canonical_target ) && ! is_link( $canonical_target );
	}

	/** @param RunState $state */
	private function cleanup_artifact( PreparedArchive $artifact, array &$state ): void {
		$state['cleanup_attempted'] = true;
		try {
			$artifact->cleanup();
		} catch ( Throwable $cleanup_failure ) {
			$state['cleanup_failed'] = true;
			$this->capture_reason( $cleanup_failure, $state );
		}
	}

	/** @param RunState $state */
	private function handle_failure( Throwable $failure, array &$state ): Outcome|string {
		$this->capture_reason( $failure, $state );
		if ( self::has_cleanup_failure( $failure ) ) {
			$state['cleanup_failed'] = true;
		}
		if ( null !== $state['artifact'] && ! $state['cleanup_attempted'] ) {
			$this->cleanup_artifact( $state['artifact'], $state );
		}
		$found = BranchFailure::find( $failure );
		if ( null !== $found && $found->ambiguous ) {
			throw $state['cleanup_failed'] && ! $found->cleanup_failed ? $found->with_cleanup_failed() : $found;
		}
		if ( $state['fenced'] ) {
			return Outcome::INTERRUPTED;
		}
		if ( null !== $found && null !== $found->outcome ) {
			return $found->outcome;
		}
		if ( FailureReason::ARCHIVE_CUSTODY_CHANGED === $found?->reason ) {
			return Outcome::ARCHIVE_INTEGRITY_FAILED;
		}
		return $state['stage'];
	}

	/** @param RunState $state */
	private function capture_reason( Throwable $failure, array &$state ): void {
		if ( null !== $state['reason'] ) {
			return;
		}
		$first = BranchFailure::find( $failure );
		if ( null === $first ) {
			return;
		}
		$found = $first;
		for ( $steps = 0; $steps < 8 && null === $found->reason; ++$steps ) {
			$previous = $found->getPrevious();
			if ( null === $previous ) {
				break;
			}
			$next = BranchFailure::find( $previous );
			if ( null === $next || FailureReason::CLEANUP_ALSO_FAILED === $next->reason ) {
				break;
			}
			$found = $next;
		}
		if ( null === $found->reason ) {
			$found = $first;
		}
		$state['reason'] = $found->reason;
		$state['detail'] = $found->detail;
	}

	private static function has_cleanup_failure( Throwable $failure ): bool {
		for ( $depth = 0; null !== $failure && $depth < 8; ++$depth, $failure = $failure->getPrevious() ) {
			if ( $failure instanceof BranchFailure && ( $failure->cleanup_failed || FailureReason::CLEANUP_ALSO_FAILED === $failure->reason ) ) {
				return true;
			}
		}
		return false;
	}
}
