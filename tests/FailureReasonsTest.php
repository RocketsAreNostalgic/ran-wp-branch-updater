<?php
/**
 * Unit tests for failure-reason classification across working-copy refusal, restoration,
 * maintenance markers, and archive validation.
 */

declare(strict_types=1);

namespace RAN\WPBranchUpdater\V1\Tests;

use Closure;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\WPBranchUpdater\V1\Archive\PreparedArchive;
use RAN\WPBranchUpdater\V1\GitHubFixtureProvider;
use RAN\WPBranchUpdater\V1\Runtime\BranchDeploymentRunner;
use RAN\WPBranchUpdater\V1\Runtime\BranchFailure;
use RAN\WPBranchUpdater\V1\Runtime\BranchTarget;
use RAN\WPBranchUpdater\V1\Runtime\FailureReason;
use RAN\WPBranchUpdater\V1\Runtime\Outcome;
use RAN\WPBranchUpdater\V1\Tests\Support\ConfigurableBranchHost;
use RAN\WPBranchUpdater\V1\Tests\Support\TestWorkspace;
use RAN\WPBranchUpdater\V1\Tests\Support\WordPressStubState;
use RAN\WPBranchUpdater\V1\WordPress\WordPressCorePackageExecutor;
use stdClass;
use WP_Error;

final class FailureReasonsTest extends TestCase {
	private ?TestWorkspace $workspace = null;
	private string $custody           = '';
	private string $plugins_dir       = '';
	private string $valid_plugin      = '';
	private string $valid_theme       = '';
	private string $maint_expired     = '';
	private bool $had_wp_version      = false;
	private mixed $prior_wp_version   = null;

	#[Before]
	protected function set_up(): void {
		require_once __DIR__ . '/Support/wordpress-function-stubs.php';
		WordPressStubState::reset();

		$this->had_wp_version   = array_key_exists( 'wp_version', $GLOBALS );
		$this->prior_wp_version = $this->had_wp_version ? $GLOBALS['wp_version'] : null;

		$this->workspace     = TestWorkspace::create( 'ran-branch-failure-reasons' );
		$this->custody       = $this->workspace->make_dir( 'custody' );
		$this->plugins_dir   = $this->workspace->make_dir( 'plugins' );
		$this->valid_plugin  = $this->workspace->make_zip( array( 'repository/demo/demo.php' => self::plugin_source() ) );
		$this->valid_theme   = $this->workspace->make_zip( array( 'repository/demo/style.css' => self::theme_style() ) );
		$this->maint_expired = $this->workspace->write_file( '.maintenance-expired', '<?php $upgrading = ' . ( time() - 601 ) . ';' );

		$this->workspace->write_file( '.maintenance-on', '<?php $upgrading = ' . time() . ';' );
		$this->workspace->write_file( '.maintenance-malformed', '<?php $upgrading = "invalid";' );
		$this->workspace->write_file( '.maintenance-overflow', '<?php $upgrading = 9999999999999999999;' );
		$this->workspace->write_file( '.maintenance-oversized', '<?php $upgrading = ' . ( time() - 601 ) . ';' . str_repeat( ' ', 520 ) );
		symlink( $this->maint_expired, $this->workspace->path( '.maintenance-symlink' ) );
	}

	#[After]
	protected function tear_down(): void {
		if ( $this->had_wp_version ) {
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore prior $wp_version test global state.
			$GLOBALS['wp_version'] = $this->prior_wp_version;
		} else {
			unset( $GLOBALS['wp_version'] );
		}
		WordPressStubState::reset();
		$this->workspace?->cleanup();
		$this->workspace = null;
	}

	#[DataProvider( 'package_types' )]
	public function test_working_copy_markers_are_refused_unconditionally( string $package_type ): void {
		self::assertNotNull( $this->workspace );
		$working_root = $this->workspace->make_dir( 'working-copy' );
		$working_demo = $this->workspace->make_dir( 'working-copy/demo' );

		foreach ( array( '.git', '.svn', '.hg', '.bzr' ) as $marker ) {
			foreach ( array( 'file', 'directory', 'symlink', 'dangling' ) as $kind ) {
				$marker_path = $working_demo . '/' . $marker;
				if ( 'directory' === $kind ) {
					$this->workspace->make_dir( 'working-copy/demo/' . $marker );
				} elseif ( 'file' === $kind ) {
					$this->workspace->write_file( 'working-copy/demo/' . $marker, 'marker' );
				} else {
					symlink( 'symlink' === $kind ? __FILE__ : $working_root . '/missing', $marker_path );
				}
				try {
					[$outcome, $host] = $this->run_scenario( package_type: $package_type, target_directory: $working_demo );
					self::assertSame( array( Outcome::POLICY_BLOCKED, FailureReason::TARGET_IS_WORKING_COPY, 0 ), array( $outcome, $host->reason, $host->fence_calls ), $package_type . '/' . $marker . '/' . $kind );
				} finally {
					if ( 'directory' === $kind ) {
						TestWorkspace::remove_tree( $marker_path );
					} else {
						// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove VCS file/symlink marker.
						unlink( $marker_path );
					}
				}
			}
		}
	}

	/** @return array<string,array{0:string}> */
	public static function package_types(): array {
		return array(
			'plugin' => array( 'plugin' ),
			'theme'  => array( 'theme' ),
		);
	}

	public function test_symlinked_target_refused_unconditionally_and_vcs_ancestor_honors_opt_in(): void {
		self::assertNotNull( $this->workspace );
		$symlink_real   = $this->workspace->make_dir( 'symlink-real-demo' );
		$symlink_target = $this->workspace->path( 'symlink-link-demo' );
		symlink( $symlink_real, $symlink_target );

		foreach ( array( false, true ) as $allow_parent ) {
			[$outcome, $host] = $this->run_scenario( target_directory: $symlink_target, allow_parent_vcs_checkout: $allow_parent );
			self::assertSame( array( Outcome::POLICY_BLOCKED, FailureReason::TARGET_IS_SYMLINK, 0 ), array( $outcome, $host->reason, $host->fence_calls ) );
		}

		$vcs_parent   = $this->workspace->make_dir( 'vcs-parent-repo/nested/demo' );
		$parent_alias = $this->workspace->path( 'alias-parent' );
		$this->workspace->write_file( 'vcs-parent-repo/.git', 'gitdir: /tmp/fake' );
		symlink( dirname( $vcs_parent ), $parent_alias );

		[$blocked, $blocked_host] = $this->run_scenario( target_directory: $parent_alias . '/demo', allow_parent_vcs_checkout: false );
		self::assertSame( array( Outcome::POLICY_BLOCKED, FailureReason::PARENT_VCS_CHECKOUT, 0 ), array( $blocked, $blocked_host->reason, $blocked_host->fence_calls ) );
		self::assertSame( Outcome::DEPLOYED, $this->run_scenario( target_directory: $parent_alias . '/demo', allow_parent_vcs_checkout: true )[0] );
	}

	public function test_core_execution_failures_and_restoration_classification(): void {
		foreach ( array(
			'wp_error copy_failed' => array( static fn (): WP_Error => new WP_Error( 'copy_failed', '/var/www/secret' ), Outcome::UPGRADER_FAILED, FailureReason::CORE_WORDPRESS_FAILED, 'copy_failed' ),
			'refused'              => array( static fn (): bool => false, Outcome::UPGRADER_FAILED, FailureReason::CORE_WORDPRESS_REFUSED, null ),
			'uncertain'            => array( static fn (): null => null, Outcome::RESTORATION_UNCERTAIN, FailureReason::CORE_WORDPRESS_UNCERTAIN, null ),
			'mismatch'             => array( static fn (): bool => true, Outcome::RESTORATION_UNCERTAIN, FailureReason::CORE_OPERATION_MISMATCH, null ),
		) as $label => [$core_op, $expected_outcome, $expected_reason, $expected_detail] ) {
			[$outcome, $host] = $this->run_scenario( core_op: $core_op );
			self::assertSame( array( $expected_outcome, $expected_reason, $expected_detail ), array( $outcome, $host->reason, $host->detail ), $label );
		}
	}

	public function test_fresh_install_failure_classifies_absent_preexisting_and_leftover_target(): void {
		self::assertNotNull( $this->workspace );
		$workspace = $this->workspace;

		[$absent, $absent_host] = $this->run_scenario( operation: 'install', target_directory: $this->plugins_dir . '/demo', core_op: static fn (): WP_Error => new WP_Error( 'copy_failed', 'err' ) );
		self::assertSame( array( Outcome::UPGRADER_FAILED, FailureReason::CORE_WORDPRESS_FAILED ), array( $absent, $absent_host->reason ) );

		$workspace->make_dir( 'plugins/demo' );
		[$existing, $existing_host] = $this->run_scenario( operation: 'install', target_directory: $this->plugins_dir . '/demo' );
		self::assertSame( array( Outcome::POLICY_BLOCKED, null, 0 ), array( $existing, $existing_host->reason, $existing_host->fence_calls ) );
		TestWorkspace::remove_tree( $this->plugins_dir . '/demo' );

		[$leftover, $leftover_host] = $this->run_scenario(
			operation: 'install',
			target_directory: $this->plugins_dir . '/demo',
			core_op: static function () use ( $workspace ): WP_Error {
				$workspace->make_dir( 'plugins/demo' );
				return new WP_Error( 'copy_failed', 'err' );
			}
		);
		self::assertSame( array( Outcome::RESTORATION_UNCERTAIN, FailureReason::CORE_WORDPRESS_FAILED ), array( $leftover, $leftover_host->reason ) );
	}

	public function test_unreadable_and_changed_restored_baselines_retain_core_detail(): void {
		[$unreadable, $unreadable_host] = $this->run_scenario( restored: null, core_op: static fn (): WP_Error => new WP_Error( 'copy_failed', 'err' ) );
		self::assertSame( array( Outcome::RESTORATION_UNCERTAIN, FailureReason::BASELINE_UNREADABLE, 'copy_failed' ), array( $unreadable, $unreadable_host->reason, $unreadable_host->detail ) );

		$changed_snapshot         = array(
			'identifier' => 'demo/demo.php',
			'version'    => '9.9.9',
			'active'     => false,
		);
		[$changed, $changed_host] = $this->run_scenario( restored: $changed_snapshot, core_op: static fn (): WP_Error => new WP_Error( 'remove_old_failed', 'err' ) );
		self::assertSame( array( Outcome::RESTORATION_UNCERTAIN, FailureReason::BASELINE_CHANGED, 'remove_old_failed' ), array( $changed, $changed_host->reason, $changed_host->detail ) );
	}

	public function test_maintenance_marker_states_fail_closed_or_allow_expired(): void {
		self::assertNotNull( $this->workspace );
		[$fresh, $fresh_host] = $this->run_scenario( maintenance_active: true );
		self::assertSame( array( Outcome::DEPLOYMENT_MAINTENANCE_ACTIVE, FailureReason::PREFLIGHT_MAINTENANCE_ACTIVE ), array( $fresh, $fresh_host->reason ) );
		self::assertSame( Outcome::DEPLOYED, $this->run_scenario( maintenance_path: $this->maint_expired )[0] );

		foreach ( array( '.maintenance-malformed', '.maintenance-overflow', '.maintenance-oversized', '.maintenance-symlink' ) as $relative_path ) {
			[$bad, $bad_host] = $this->run_scenario( maintenance_path: $this->workspace->path( $relative_path ) );
			self::assertSame( array( Outcome::DEPLOYMENT_MAINTENANCE_ACTIVE, FailureReason::PREFLIGHT_MAINTENANCE_ACTIVE ), array( $bad, $bad_host->reason ), $relative_path );
		}
	}

	public function test_identifier_mismatch_and_ref_mismatch_record_exact_reasons(): void {
		[$id_outcome, $id_host] = $this->run_scenario( operation: 'install', expected_identifier: 'demo/demo.php', installed_identifier: 'demo/other.php' );
		self::assertSame( array( Outcome::PERSISTENCE_UNCERTAIN, FailureReason::IDENTIFIER_MISMATCH ), array( $id_outcome, $id_host->reason ) );

		[$ref_outcome, $ref_host] = $this->run_scenario( selected_commit: str_repeat( 'b', 40 ) );
		self::assertSame( array( Outcome::PROVIDER_FAILED, FailureReason::REF_MISMATCH ), array( $ref_outcome, $ref_host->reason ) );
	}

	public function test_archive_validation_failure_reasons_and_version_details(): void {
		self::assertNotNull( $this->workspace );
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Isolated test fixture models WordPress $wp_version global.
		$GLOBALS['wp_version'] = '6.5';
		$raw_not_zip           = $this->workspace->write_file( 'not-a-zip.bin', 'not a zip' );

		$cases = array(
			'not a zip'                => array( $raw_not_zip, FailureReason::ZIP_INVALID, null, 'plugin', 'demo' ),
			'unsafe path'              => array( $this->workspace->make_zip( array( 'repository/../demo/demo.php' => self::plugin_source() ) ), FailureReason::PATH_UNSAFE, 'path_dot_segment', 'plugin', 'demo' ),
			'root vcs marker'          => array(
				$this->workspace->make_zip(
					array(
						'repository/demo/demo.php' => self::plugin_source(),
						'repository/.git/config'   => '[core]',
					)
				),
				FailureReason::PATH_UNSAFE,
				'path_root_vcs_marker',
				'plugin',
				'demo',
			),
			'missing subdirectory'     => array( $this->workspace->make_zip( array( 'repository/other/demo.php' => self::plugin_source() ) ), FailureReason::SUBDIRECTORY_MISSING, null, 'plugin', 'demo' ),
			'package dir missing'      => array( $this->workspace->make_zip( array( 'repository/' => null ) ), FailureReason::PACKAGE_DIR_MISSING, null, 'plugin', null ),
			'plugin got theme'         => array( $this->workspace->make_zip( array( 'repository/demo/style.css' => self::theme_style() ) ), FailureReason::PACKAGE_TYPE_MISMATCH, null, 'plugin', 'demo' ),
			'requires newer php'       => array( $this->workspace->make_zip( array( 'repository/demo/demo.php' => self::plugin_source( "Plugin Name: Demo\nVersion: 1.2.3\nRequires PHP: 99.0" ) ) ), FailureReason::REQUIRES_NEWER_PHP, '99.0', 'plugin', 'demo' ),
			'requires newer wordpress' => array( $this->workspace->make_zip( array( 'repository/demo/demo.php' => self::plugin_source( "Plugin Name: Demo\nVersion: 1.2.3\nRequires at least: 99.1" ) ) ), FailureReason::REQUIRES_NEWER_WP, '99.1', 'plugin', 'demo' ),
			'duplicate template'       => array( $this->workspace->make_zip( array( 'repository/demo/style.css' => self::theme_style( "Theme Name: Demo\nVersion: 1.2.3\nTemplate: a\nTemplate: b" ) ) ), FailureReason::HEADER_UNREADABLE, 'Template', 'theme', 'demo' ),
		);

		foreach ( $cases as $label => [$zip_path, $expected_reason, $expected_detail, $pkg_type, $subdir] ) {
			[$outcome, $host] = $this->run_scenario( package_type: $pkg_type, operation: 'install', subdirectory: $subdir, zip: $zip_path );
			self::assertSame( array( Outcome::ARCHIVE_INTEGRITY_FAILED, $expected_reason, $expected_detail, 0 ), array( $outcome, $host->reason, $host->detail, $host->fence_calls ), $label );
		}
	}

	private static function plugin_source( string $headers = "Plugin Name: Demo\nVersion: 1.2.3" ): string {
		return "<?php\n/*\n{$headers}\n*/\n";
	}

	private static function theme_style( string $headers = "Theme Name: Demo\nVersion: 1.2.3" ): string {
		return "/*\n{$headers}\n*/\n";
	}

	/**
	 * @param array{identifier:string,version:string,active:bool}|false|null $restored
	 * @return array{0:Outcome|string,1:ConfigurableBranchHost}
	 */
	private function run_scenario(
		string $package_type = 'plugin',
		string $operation = 'update',
		?string $subdirectory = 'demo',
		?string $expected_identifier = null,
		string $installed_identifier = 'demo/demo.php',
		?string $selected_commit = null,
		bool $allow_parent_vcs_checkout = false,
		?string $zip = null,
		?Closure $core_op = null,
		?string $target_directory = null,
		?string $maintenance_path = null,
		bool $maintenance_active = false,
		array|false|null $restored = false,
	): array {
		self::assertNotNull( $this->workspace );
		$id        = 'update' === $operation ? ( 'theme' === $package_type ? 'demo' : 'demo/demo.php' ) : null;
		$target    = new BranchTarget( $package_type, 'demo', $operation, $subdirectory, $id, $expected_identifier, $selected_commit, false, $allow_parent_vcs_checkout );
		$fixture   = $zip ?? ( 'theme' === $package_type ? $this->valid_theme : $this->valid_plugin );
		$custody   = $this->custody;
		$acquire   = static function () use ( $fixture, $target, $custody ): PreparedArchive {
			$provider = new GitHubFixtureProvider( $fixture, 'abc123' );
			try {
				return PreparedArchive::download_and_validate( $provider->resolved_ref(), $provider->acquire(), $target, $custody, 10485760 );
			} catch ( BranchFailure $failure ) {
				throw BranchFailure::host_outcome( 'archive_integrity_failed', $failure->reason, $failure->detail, $failure );
			}
		};
		$baseline  = 'install' === $operation
			? null
			: array(
				'identifier' => 'demo/demo.php',
				'version'    => '1.0.0',
				'active'     => false,
			);
		$installed = array(
			'identifier' => $installed_identifier,
			'version'    => '1.2.3',
			'active'     => false,
		);
		$host      = new ConfigurableBranchHost( $acquire, pre_lock: $baseline, locked: $baseline, installed: $installed, restored: false === $restored ? $baseline : $restored );
		$executor  = new WordPressCorePackageExecutor(
			$core_op ?? static function ( string $action, string $type, string $archive_path ) use ( $id ): mixed {
				$extra = array(
					'type'   => $type,
					'action' => $action,
				);
				if ( null !== $id ) {
					$extra[ $type ] = $id;
				}
				WordPressStubState::apply_filters( 'upgrader_pre_download', false, $archive_path, null, $extra );
				WordPressStubState::do_action( 'upgrader_process_complete', new stdClass(), $extra );
				return true;
			}
		);
		$target_d  = $target_directory ?? $this->plugins_dir . '/demo';
		$maint_p   = $maintenance_path ?? ( $maintenance_active ? $this->workspace->path( '.maintenance-on' ) : $this->workspace->path( '.maintenance-off' ) );
		$runner    = new BranchDeploymentRunner( $executor, $maint_p, static fn (): string => $target_d );

		return array( $runner->run( $target, $host ), $host );
	}
}
