<?php
/**
 * Unit tests for deploy_plugin()/deploy_theme() install guards, VCS protection, and staging cleanup.
 *
 * Exercises pre-lock/locked TOCTOU refusals, resolved_ref validation, parent VCS opt-in,
 * direct-filesystem checks, and abrupt-termination staging-directory shutdown cleanup.
 */

declare(strict_types=1);

namespace RAN\WPBranchUpdater\V1\Tests;

use Closure;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use RAN\WPBranchUpdater\V1\Archive\PreparedArchive;
use RAN\WPBranchUpdater\V1\Runtime\BranchDeploymentOptions;
use RAN\WPBranchUpdater\V1\Runtime\BranchDeploymentRunner;
use RAN\WPBranchUpdater\V1\Runtime\BranchFailure;
use RAN\WPBranchUpdater\V1\Runtime\BranchTarget;
use RAN\WPBranchUpdater\V1\Runtime\FailureReason;
use RAN\WPBranchUpdater\V1\Runtime\Outcome;
use RAN\WPBranchUpdater\V1\Tests\Support\RecordingUpdaterLock;
use RAN\WPBranchUpdater\V1\Tests\Support\TestWorkspace;
use RAN\WPBranchUpdater\V1\Tests\Support\WordPressStubState;
use RAN\WPBranchUpdater\V1\WordPress\WordPressCorePackageExecutor;
use RAN\WPBranchUpdater\V1\WordPress\WordPressUpdaterLock;
use stdClass;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
final class RunnerEntrypointsGuardsTest extends TestCase {
	private ?TestWorkspace $workspace = null;
	private string $root              = '';
	private string $plugin_zip        = '';
	private ?string $seen_dest        = null;
	private int $executes             = 0;

	#[Before]
	protected function set_up(): void {
		require_once __DIR__ . '/Support/wordpress-function-stubs.php';

		$this->workspace = TestWorkspace::create( 'ran-branch-entrypoints-guards' );
		$this->root      = $this->workspace->root();
		foreach ( array( 'tmp', 'explicit', 'plugins', 'themes' ) as $dir ) {
			$this->workspace->make_dir( $dir );
		}
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- WordPress defines WP_PLUGIN_DIR.
		define( 'WP_PLUGIN_DIR', $this->root . '/plugins' );
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- WordPress defines WP_CONTENT_DIR.
		define( 'WP_CONTENT_DIR', $this->root );

		$this->plugin_zip = $this->workspace->make_zip( array( 'repository/demo/demo.php' => "<?php\n/*\nPlugin Name: Demo\nVersion: 1.0.0\n*/\n" ), 'plugin.zip' );
		$this->reset_state();
	}

	#[After]
	protected function tear_down(): void {
		unset( $GLOBALS['wp_filesystem'] );
		WordPressStubState::reset();
		$this->workspace?->cleanup();
		$this->workspace = null;
	}

	public function test_install_refuses_pre_lock_existing_folders_vcs_symlinks_case_aliases_and_installed_packages(): void {
		self::assertNotNull( $this->workspace );
		$runner = $this->make_runner();

		foreach ( array(
			array( 'plugin', 'demo', 'folder', $this->root . '/plugins/demo', null ),
			array( 'plugin', 'demo', 'vcs', $this->root . '/plugins/demo', FailureReason::TARGET_IS_WORKING_COPY ),
			array( 'plugin', 'demo', 'dangling', $this->root . '/plugins/demo', FailureReason::TARGET_IS_SYMLINK ),
			array( 'plugin', 'demo', 'symlink_dir', $this->root . '/plugins/demo', FailureReason::TARGET_IS_SYMLINK ),
			array( 'plugin', 'demo', 'case_alias', $this->root . '/plugins/Demo', null ),
			array( 'plugin', 'demo', 'installed', $this->root . '/plugins/demo', null ),
			array( 'theme', 'alt', 'folder', $this->root . '/themes/alt', null ),
			array( 'theme', 'alt', 'vcs', $this->root . '/themes/alt', FailureReason::TARGET_IS_WORKING_COPY ),
			array( 'theme', 'alt', 'symlink_dir', $this->root . '/themes/alt', FailureReason::TARGET_IS_SYMLINK ),
			array( 'theme', 'alt', 'installed', $this->root . '/themes/alt', null ),
		) as [$pkg_type, $slug, $case, $target_path, $expected_reason] ) {
			$this->reset_state();
			if ( in_array( $case, array( 'folder', 'case_alias', 'vcs' ), true ) ) {
				$this->workspace->make_dir( substr( $target_path, strlen( $this->root ) + 1 ) );
				if ( 'vcs' === $case ) {
					$this->workspace->write_file( substr( $target_path, strlen( $this->root ) + 1 ) . '/.git', 'gitdir: /tmp/fake' );
				}
			} elseif ( 'dangling' === $case ) {
				symlink( $this->root . '/missing-target', $target_path );
			} elseif ( 'symlink_dir' === $case ) {
				$this->workspace->make_dir( 'symlink-real-' . $slug );
				symlink( $this->root . '/symlink-real-' . $slug, $target_path );
			} elseif ( 'plugin' === $pkg_type ) {
				WordPressStubState::$disk_plugins['demo/demo.php'] = array( 'Version' => '1.0.0' );
			} else {
				WordPressStubState::$disk_themes['alt'] = '1.0.0';
			}

			try {
				$downloaded = false;
				$lock       = new RecordingUpdaterLock();
				$cb         = static function () use ( &$downloaded ): void {
					$downloaded = true;
				};
				$opts       = new BranchDeploymentOptions( operation: 'install', subdirectory: $slug, lock: $lock );
				$res        = 'plugin' === $pkg_type ? $runner->deploy_plugin( $slug, 'ref-1', $cb, $opts ) : $runner->deploy_theme( $slug, 'ref-1', $cb, $opts );

				self::assertSame(
					array( Outcome::POLICY_BLOCKED, $expected_reason, false, false, 0, 0, array() ),
					array( $res['outcome'], $res['reason'], $res['cleanup_failed'], $downloaded, $lock->calls, $this->executes, glob( $this->root . '/tmp/ran-branch-updater-*' ) ),
					$pkg_type . ' install pre-lock refused (' . $case . ')'
				);
			} finally {
				if ( in_array( $case, array( 'folder', 'case_alias', 'vcs' ), true ) ) {
					TestWorkspace::remove_tree( $target_path );
				} elseif ( 'dangling' === $case ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Clean dangling symlink.
					unlink( $target_path );
				} elseif ( 'symlink_dir' === $case ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Clean live target symlink.
					unlink( $target_path );
					TestWorkspace::remove_tree( $this->root . '/symlink-real-' . $slug );
				}
			}
		}
	}

	public function test_install_refuses_locked_toctou_disk_vcs_and_registry_appearances(): void {
		self::assertNotNull( $this->workspace );
		$runner    = $this->make_runner();
		$workspace = $this->workspace;

		foreach ( array(
			'disk'     => null,
			'vcs'      => FailureReason::TARGET_IS_WORKING_COPY,
			'registry' => null,
		) as $toctou => $expected_reason ) {
			$this->reset_state();
			$lock = new class( $toctou, $workspace ) extends WordPressUpdaterLock {
				public int $calls = 0;
				public function __construct( private string $toctou, private TestWorkspace $workspace ) {}
				public function run( callable $operation ): mixed {
					++$this->calls;
					if ( 'disk' === $this->toctou || 'vcs' === $this->toctou ) {
						$this->workspace->make_dir( 'plugins/demo' );
						if ( 'vcs' === $this->toctou ) {
							$this->workspace->write_file( 'plugins/demo/.git', 'gitdir: /tmp/fake' );
						}
					} else {
						WordPressStubState::$disk_plugins['demo/demo.php'] = array( 'Version' => '1.0.0' );
					}
					return $operation();
				}
			};
			try {
				$res = $runner->deploy_plugin( 'demo', 'ref-1', $this->copy_zip( $this->plugin_zip ), new BranchDeploymentOptions( operation: 'install', subdirectory: 'demo', lock: $lock ) );
				self::assertSame( array( Outcome::POLICY_BLOCKED, $expected_reason, false, 1, 0 ), array( $res['outcome'], $res['reason'], $res['cleanup_failed'], $lock->calls, $this->executes ), $toctou );
				self::assertIsString( $this->seen_dest );
				self::assertDirectoryDoesNotExist( dirname( $this->seen_dest ) );
			} finally {
				if ( 'disk' === $toctou || 'vcs' === $toctou ) {
					TestWorkspace::remove_tree( $this->root . '/plugins/demo' );
				}
			}
		}
	}

	public function test_rejects_empty_whitespace_and_control_char_resolved_ref_without_creating_staging_dir(): void {
		$runner         = $this->make_runner();
		$target_for_ref = new BranchTarget( 'plugin', 'demo', 'install', 'demo' );
		$noop           = static function (): void {};

		foreach ( array( '', '   ', "\t", "main\n", "main\0", "ref\x7F" ) as $bad_ref ) {
			foreach ( array(
				fn () => PreparedArchive::download_and_validate( $bad_ref, $noop, $target_for_ref, $this->root . '/explicit' ),
				static fn () => $runner->deploy_plugin( 'demo', $bad_ref, $noop, new BranchDeploymentOptions( operation: 'install' ) ),
				static fn () => $runner->deploy_theme( 'alt', $bad_ref, $noop, new BranchDeploymentOptions( operation: 'install' ) ),
			) as $call ) {
				try {
					$call();
					self::fail( 'Expected InvalidArgumentException for invalid resolved_ref.' );
				} catch ( InvalidArgumentException ) {
					$this->addToAssertionCount( 1 );
				}
			}
		}
		self::assertSame( array(), glob( $this->root . '/tmp/ran-branch-updater-*' ) );
	}

	public function test_default_staging_dir_uniqueness_cleanup_and_explicit_dir_preservation(): void {
		$runner = $this->make_runner();

		$this->reset_state();
		$res_a  = $runner->deploy_plugin( 'demo', 'ref-a', $this->copy_zip( $this->plugin_zip ), new BranchDeploymentOptions( operation: 'install', subdirectory: 'demo', lock: new RecordingUpdaterLock() ) );
		$seen_a = $this->seen_dest;
		$this->reset_state();
		$res_b  = $runner->deploy_plugin( 'demo', 'ref-b', $this->copy_zip( $this->plugin_zip ), new BranchDeploymentOptions( operation: 'install', subdirectory: 'demo', lock: new RecordingUpdaterLock() ) );
		$seen_b = $this->seen_dest;

		self::assertSame( array( Outcome::DEPLOYED, Outcome::DEPLOYED ), array( $res_a['outcome'], $res_b['outcome'] ) );
		self::assertIsString( $seen_a );
		self::assertIsString( $seen_b );
		self::assertNotSame( dirname( $seen_a ), dirname( $seen_b ) );
		self::assertDirectoryDoesNotExist( dirname( $seen_a ) );
		self::assertDirectoryDoesNotExist( dirname( $seen_b ) );

		foreach ( array( false, true ) as $with_stray ) {
			$this->reset_state();
			$extra  = $with_stray ? static function ( string $dest ): void {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Drop stray file to force rmdir failure on ambiguous throw.
				file_put_contents( dirname( $dest ) . '/stray.tmp', 'keep' );
			} : null;
			$caught = TestWorkspace::assert_throws(
				fn () => $runner->deploy_plugin( 'demo', 'ref-ambig', $this->copy_zip( $this->plugin_zip, $extra ), new BranchDeploymentOptions( operation: 'install', subdirectory: 'demo', lock: new RecordingUpdaterLock( BranchFailure::ambiguous( FailureReason::LOCK_STORAGE ) ) ) ),
				BranchFailure::class,
				'ambiguous BranchFailure escapes'
			);
			self::assertIsString( $this->seen_dest );
			self::assertSame( array( true, FailureReason::LOCK_STORAGE, $with_stray, $with_stray ), array( $caught->ambiguous, $caught->reason, $caught->cleanup_failed, is_dir( dirname( $this->seen_dest ) ) ) );
			if ( $with_stray ) {
				TestWorkspace::remove_tree( dirname( $this->seen_dest ) );
			}
		}

		foreach ( array(
			array( 'deployed', true, Outcome::DEPLOYED, FailureReason::CLEANUP_ALSO_FAILED ),
			array( 'zip_invalid', false, Outcome::ARCHIVE_DOWNLOAD_FAILED, FailureReason::ZIP_INVALID ),
		) as [$label, $write_zip, $expected_out, $expected_reason] ) {
			$this->reset_state();
			$drop_stray = function ( string $dest ): void {
				$this->seen_dest = $dest;
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Drop stray file to force rmdir failure.
				file_put_contents( dirname( $dest ) . '/stray.tmp', 'keep' );
			};
			$res_stray  = $runner->deploy_plugin( 'demo', 'ref-stray', $write_zip ? $this->copy_zip( $this->plugin_zip, $drop_stray ) : $drop_stray, new BranchDeploymentOptions( operation: 'install', subdirectory: 'demo', lock: new RecordingUpdaterLock() ) );
			self::assertSame( array( $expected_out, true, $expected_reason ), array( $res_stray['outcome'], $res_stray['cleanup_failed'], $res_stray['reason'] ), $label );
			self::assertIsString( $this->seen_dest );
			self::assertDirectoryExists( dirname( $this->seen_dest ) );
			TestWorkspace::remove_tree( dirname( $this->seen_dest ) );
		}

		$this->reset_state();
		$res_exp = $runner->deploy_plugin( 'demo', 'ref-exp', $this->copy_zip( $this->plugin_zip ), new BranchDeploymentOptions( operation: 'install', staging_directory: $this->root . '/explicit', subdirectory: 'demo', lock: new RecordingUpdaterLock() ) );
		self::assertSame( array( Outcome::DEPLOYED, false, true ), array( $res_exp['outcome'], $res_exp['cleanup_failed'], is_dir( $this->root . '/explicit' ) ) );
	}

	public function test_parent_vcs_checkout_guard_honors_opt_in_while_direct_target_vcs_remains_unconditional(): void {
		self::assertNotNull( $this->workspace );
		$runner     = $this->make_runner();
		$parent_git = $this->workspace->write_file( 'plugins/.git', 'gitdir: /tmp/parent' );

		try {
			$this->reset_state();
			$refused = $runner->deploy_plugin( 'demo', 'ref-parent', $this->copy_zip( $this->plugin_zip ), new BranchDeploymentOptions( operation: 'install', subdirectory: 'demo', lock: new RecordingUpdaterLock() ) );
			self::assertSame( array( Outcome::POLICY_BLOCKED, FailureReason::PARENT_VCS_CHECKOUT, 0 ), array( $refused['outcome'], $refused['reason'], $this->executes ) );

			$this->reset_state();
			$allowed = $runner->deploy_plugin( 'demo', 'ref-parent-optin', $this->copy_zip( $this->plugin_zip ), new BranchDeploymentOptions( operation: 'install', subdirectory: 'demo', allow_parent_vcs_checkout: true, lock: new RecordingUpdaterLock() ) );
			self::assertSame( array( Outcome::DEPLOYED, 1 ), array( $allowed['outcome'], $this->executes ) );

			$this->reset_state();
			$this->workspace->write_file( 'plugins/demo/.git', 'gitdir: /tmp/direct' );
			$direct = $runner->deploy_plugin( 'demo', 'ref-direct', $this->copy_zip( $this->plugin_zip ), new BranchDeploymentOptions( operation: 'install', subdirectory: 'demo', allow_parent_vcs_checkout: true, lock: new RecordingUpdaterLock() ) );
			self::assertSame( array( Outcome::POLICY_BLOCKED, FailureReason::TARGET_IS_WORKING_COPY, 0 ), array( $direct['outcome'], $direct['reason'], $this->executes ) );
			TestWorkspace::remove_tree( $this->root . '/plugins/demo' );
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Clean parent .git marker.
			unlink( $parent_git );
		}
	}

	public function test_non_direct_filesystem_fails_closed_pre_lock(): void {
		$this->reset_state();
		$downloaded = false;
		$lock       = new RecordingUpdaterLock();
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Isolated test fixture models non-direct WordPress $wp_filesystem global.
		$GLOBALS['wp_filesystem'] = new stdClass();

		try {
			$res = $this->make_runner()->deploy_plugin(
				'demo',
				'ref-fs',
				static function () use ( &$downloaded ): void {
					$downloaded = true;
				},
				new BranchDeploymentOptions( operation: 'install', subdirectory: 'demo', lock: $lock )
			);
			self::assertSame( array( Outcome::PREFLIGHT_FAILED, FailureReason::FILESYSTEM_UNSUPPORTED, false, 0, 0 ), array( $res['outcome'], $res['reason'], $downloaded, $lock->calls, $this->executes ) );
		} finally {
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore isolated fixture $wp_filesystem global.
			$GLOBALS['wp_filesystem'] = null;
		}
	}

	public function test_abrupt_termination_cleans_staged_archive_and_owned_staging_dir_on_shutdown(): void {
		self::assertNotNull( $this->workspace );
		$owned_report = $this->workspace->path( 'owned-staging-report.txt' );
		$probe        = $this->workspace->write_file(
			'fatal-owned-staging-probe.php',
			'<?php declare(strict_types=1); require $argv[1]; require_once $argv[2];'
			. '$root = $argv[3]; $zip = $argv[4]; $report = $argv[5];'
			. 'define( "WP_PLUGIN_DIR", $root . "/plugins" ); define( "WP_CONTENT_DIR", $root );'
			. '\RAN\WPBranchUpdater\V1\Tests\Support\WordPressStubState::reset( $root . "/themes", $root . "/tmp" );'
			. '$s = (object) array( "dir" => "", "file" => "" );'
			. 'register_shutdown_function( static function () use ( $report, $s ): void { \RAN\WPBranchUpdater\V1\Tests\Support\WordPressStubState::do_action( "shutdown" ); file_put_contents( $report, implode( ",", array( "" !== $s->dir ? 1 : 0, "" !== $s->file && is_file( $s->file ) ? 1 : 0, "" !== $s->dir && is_dir( $s->dir ) ? 1 : 0 ) ) ); } );'
			. '$r = new \RAN\WPBranchUpdater\V1\Runtime\BranchDeploymentRunner( new \RAN\WPBranchUpdater\V1\WordPress\WordPressCorePackageExecutor( static function ( string $a, string $t, string $p ) use ( $s ): mixed { unset( $a, $t ); $s->file = $p; $s->dir = dirname( $p ); exit( 1 ); } ), $root . "/.maintenance" );'
			. '$r->deploy_plugin( "demo", "ref-fatal-dir", static function ( string $d, int $m ) use ( $zip ): void { unset( $m ); copy( $zip, $d ); }, new \RAN\WPBranchUpdater\V1\Runtime\BranchDeploymentOptions( operation: "install", subdirectory: "demo", lock: new \RAN\WPBranchUpdater\V1\Tests\Support\RecordingUpdaterLock() ) ); exit( 0 );'
		);
		$owned_result = TestWorkspace::run_php_child( array( $probe, dirname( __DIR__ ) . '/vendor/autoload.php', __DIR__ . '/Support/wordpress-function-stubs.php', $this->root, $this->plugin_zip, $owned_report ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read local report written by child shutdown handler.
		$owned_raw = is_file( $owned_report ) ? file_get_contents( $owned_report ) : false;
		self::assertNotSame( 0, $owned_result['exit_code'] );
		self::assertSame( '1,0,0', trim( (string) $owned_raw ) );
	}

	public function test_standalone_wordpress_host_fails_closed_when_get_filesystem_method_is_absent(): void {
		self::assertNotNull( $this->workspace );
		$fs_probe = $this->workspace->write_file(
			'fs-absent-probe.php',
			'<?php require $argv[1];'
			. '$target = new \RAN\WPBranchUpdater\V1\Runtime\BranchTarget( "plugin", "demo", "install" );'
			. '$host = new \RAN\WPBranchUpdater\V1\Runtime\StandaloneWordPressHost( $target, static fn (): never => throw new \RuntimeException( "unused" ), new \RAN\WPBranchUpdater\V1\WordPress\WordPressUpdaterLock() );'
			. 'try { $host->assert_mutation_allowed(); echo "ALLOW"; } catch ( \RAN\WPBranchUpdater\V1\Runtime\BranchFailure $e ) { echo ( $e->outcome?->value ?? "" ) . ":" . ( $e->reason?->value ?? "" ); }'
		);
		$fs_child = TestWorkspace::run_php_child( array( $fs_probe, dirname( __DIR__ ) . '/vendor/autoload.php' ) );
		self::assertSame( array( 0, 'preflight_failed:filesystem_unsupported' ), array( $fs_child['exit_code'], $fs_child['stdout'] ) );
	}

	private function reset_state(): void {
		WordPressStubState::reset( $this->root . '/themes', $this->root . '/tmp' );
		$this->seen_dest = null;
		$this->executes  = 0;
	}

	/**
	 * @param (Closure(string): void)|null $extra
	 * @return Closure(string, int): void
	 */
	private function copy_zip( string $source, ?Closure $extra = null ): Closure {
		return function ( string $dest, int $max ) use ( $source, $extra ): void {
			unset( $max );
			$this->seen_dest = $dest;
			copy( $source, $dest );
			if ( null !== $extra ) {
				$extra( $dest );
			}
		};
	}

	private function make_runner(): BranchDeploymentRunner {
		return new BranchDeploymentRunner(
			new WordPressCorePackageExecutor(
				function ( string $action, string $type, string $archive_path, ?object $offer ): mixed {
					unset( $offer );
					++$this->executes;
					$extra = array(
						'type'   => $type,
						'action' => $action,
					);
					WordPressStubState::apply_filters( 'upgrader_pre_download', false, $archive_path, null, $extra );
					WordPressStubState::$disk_plugins['demo/demo.php'] = array( 'Version' => '1.0.0' );
					WordPressStubState::do_action( 'upgrader_process_complete', new stdClass(), $extra );
					return true;
				}
			),
			$this->root . '/.maintenance'
		);
	}
}
