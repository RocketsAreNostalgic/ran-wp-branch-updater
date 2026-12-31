<?php
/**
 * Unit tests for BranchDeploymentRunner::deploy_plugin().
 *
 * Covers containment, cache refresh, missing-target refusal, Multisite network_active
 * continuity, file-mod policy, and ambiguous failure escalation.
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
final class RunnerEntrypointsPluginTest extends TestCase {
	private ?TestWorkspace $workspace = null;
	private string $root              = '';
	private string $zip_v1            = '';
	private string $zip_v2            = '';
	private ?string $seen_dest        = null;
	private int $executes             = 0;
	private bool $activate            = false;
	private ?bool $set_net_active     = null;
	private string $next_version      = '1.0.0';
	private string $next_file         = 'demo/demo.php';

	#[Before]
	protected function set_up(): void {
		require_once __DIR__ . '/Support/wordpress-function-stubs.php';

		$this->workspace = TestWorkspace::create( 'ran-branch-entrypoints-plugin' );
		$this->root      = $this->workspace->root();
		foreach ( array( 'tmp', 'plugins/demo', 'plugins-demo', 'outside' ) as $dir ) {
			$this->workspace->make_dir( $dir );
		}
		$this->workspace->write_file( 'outside/demo.php', "<?php\n" );
		symlink( $this->root . '/outside', $this->root . '/plugins/linked' );
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- WordPress defines WP_PLUGIN_DIR.
		define( 'WP_PLUGIN_DIR', $this->root . '/plugins' );

		$this->zip_v1 = $this->workspace->make_zip( array( 'repository/demo/demo.php' => "<?php\n/*\nPlugin Name: Demo\nVersion: 1.0.0\n*/\n" ), 'p1.zip' );
		$this->zip_v2 = $this->workspace->make_zip( array( 'repository/demo/demo.php' => "<?php\n/*\nPlugin Name: Demo\nVersion: 2.0.0\n*/\n" ), 'p2.zip' );
		$this->reset_state( $this->root . '/tmp' );
	}

	#[After]
	protected function tear_down(): void {
		WordPressStubState::reset();
		$this->workspace?->cleanup();
		$this->workspace = null;
	}

	public function test_update_uses_default_staging_dir_preserves_active_state_and_normalizes_absolute_path(): void {
		self::assertNotNull( $this->workspace );
		$runner = $this->make_runner();

		$this->reset_state( $this->root . '/tmp/' );
		WordPressStubState::$disk_plugins['demo/demo.php'] = array( 'Version' => '1.0.0' );
		WordPressStubState::$active_plugins                = array( 'demo/demo.php' );
		$this->next_version                                = '2.0.0';
		$lock = new RecordingUpdaterLock();
		$res  = $runner->deploy_plugin( 'demo/demo.php', 'ref-2', $this->copy_zip( $this->zip_v2 ), new BranchDeploymentOptions( subdirectory: 'demo', lock: $lock ) );

		self::assertSame(
			array( Outcome::DEPLOYED, null, false, '2.0.0', true, 1 ),
			array( $res['outcome'], $res['reason'], $res['cleanup_failed'], WordPressStubState::plugin_version( 'demo/demo.php' ), is_plugin_active( 'demo/demo.php' ), $lock->calls )
		);
		self::assertIsString( $this->seen_dest );
		self::assertMatchesRegularExpression( '/\A' . preg_quote( realpath( $this->root . '/tmp' ) . DIRECTORY_SEPARATOR . 'ran-branch-updater-', '/' ) . '[0-9a-f]{32}' . preg_quote( DIRECTORY_SEPARATOR, '/' ) . '/', $this->seen_dest );
		self::assertDirectoryDoesNotExist( dirname( $this->seen_dest ) );

		$abs_file           = $this->workspace->write_file( 'plugins/demo/demo.php', "<?php\n" );
		$this->next_version = '2.0.0';
		self::assertSame( Outcome::DEPLOYED, $runner->deploy_plugin( $abs_file, 'ref-abs', $this->copy_zip( $this->zip_v2 ), new BranchDeploymentOptions( subdirectory: 'demo', lock: new RecordingUpdaterLock() ) )['outcome'] );
	}

	public function test_install_stays_inactive_derives_expected_identifier_catches_activation_and_refuses_multiple_plugins(): void {
		TestWorkspace::remove_tree( $this->root . '/plugins/demo' );
		$runner = $this->make_runner();

		$this->reset_state( $this->root . '/tmp' );
		$res = $runner->deploy_plugin( 'demo', 'ref-1', $this->copy_zip( $this->zip_v1 ), new BranchDeploymentOptions( operation: 'install', subdirectory: 'demo', lock: new RecordingUpdaterLock() ) );
		self::assertSame( array( Outcome::DEPLOYED, false ), array( $res['outcome'], is_plugin_active( 'demo/demo.php' ) ) );

		$this->reset_state( $this->root . '/tmp' );
		$wrong = $runner->deploy_plugin( 'demo/wrong.php', 'ref-1', $this->copy_zip( $this->zip_v1 ), new BranchDeploymentOptions( operation: 'install', subdirectory: 'demo', lock: new RecordingUpdaterLock() ) );
		self::assertSame( array( Outcome::ARCHIVE_DOWNLOAD_FAILED, FailureReason::IDENTITY_MISMATCH ), array( $wrong['outcome'], $wrong['reason'] ) );

		$this->reset_state( $this->root . '/tmp' );
		$this->activate = true;
		self::assertSame( Outcome::ACTIVATION_STATE_CHANGED, $runner->deploy_plugin( 'demo', 'ref-1', $this->copy_zip( $this->zip_v1 ), new BranchDeploymentOptions( operation: 'install', subdirectory: 'demo', lock: new RecordingUpdaterLock() ) )['outcome'] );

		$this->reset_state( $this->root . '/tmp' );
		WordPressStubState::$disk_plugins = array(
			'demo/a.php' => array( 'Version' => '1.0.0' ),
			'demo/b.php' => array( 'Version' => '1.0.0' ),
		);
		$multi                            = $runner->deploy_plugin( 'demo', 'ref', static function (): void {}, new BranchDeploymentOptions( operation: 'install', expected_identifier: 'demo/a.php' ) );
		self::assertSame( array( Outcome::POLICY_BLOCKED, FailureReason::MULTIPLE_PLUGINS ), array( $multi['outcome'], $multi['reason'] ) );
	}

	public function test_rejects_invalid_inputs_and_containment_escapes(): void {
		$runner = $this->make_runner();
		$noop   = static function (): void {};

		foreach ( array(
			'bare slug on update'     => static fn () => $runner->deploy_plugin( 'demo', 'ref', $noop ),
			'outside WP_PLUGIN_DIR'   => static fn () => $runner->deploy_plugin( '/tmp/demo/demo.php', 'ref', $noop ),
			'sibling prefix boundary' => fn () => $runner->deploy_plugin( $this->root . '/plugins-demo/demo.php', 'ref', $noop ),
			'symlink escape'          => fn () => $runner->deploy_plugin( $this->root . '/plugins/linked/demo.php', 'ref', $noop ),
			'dotdot traversal abs'    => fn () => $runner->deploy_plugin( $this->root . '/plugins/demo/../demo/demo.php', 'ref', $noop ),
			'dotdot traversal rel'    => static fn () => $runner->deploy_plugin( '../demo/demo.php', 'ref', $noop ),
			'nested plugin path'      => static fn () => $runner->deploy_plugin( 'a/b/c.php', 'ref', $noop ),
			'invalid operation'       => static fn () => $runner->deploy_plugin( 'demo/demo.php', 'ref', $noop, new BranchDeploymentOptions( operation: 'delete' ) ),
			'empty staging dir'       => static fn () => $runner->deploy_plugin( 'demo/demo.php', 'ref', $noop, new BranchDeploymentOptions( staging_directory: '   ' ) ),
			'max bytes zero'          => static fn () => $runner->deploy_plugin( 'demo/demo.php', 'ref', $noop, new BranchDeploymentOptions( maximum_artifact_bytes: 0 ) ),
		) as $label => $call ) {
			try {
				$call();
				self::fail( 'Expected InvalidArgumentException: ' . $label );
			} catch ( InvalidArgumentException ) {
				$this->addToAssertionCount( 1 );
			}
		}
	}

	public function test_refuses_missing_installed_plugin_on_update_and_refreshes_stale_cache(): void {
		TestWorkspace::remove_tree( $this->root . '/plugins/demo' );
		$runner = $this->make_runner();

		foreach ( array(
			'missing plugin'     => array(),
			'different mainfile' => array( 'demo/old.php' => array( 'Version' => '9.0.0' ) ),
		) as $label => $disk ) {
			$this->reset_state( $this->root . '/tmp' );
			WordPressStubState::$cached_plugins = array( 'demo/demo.php' => array( 'Version' => '1.0.0' ) );
			WordPressStubState::$disk_plugins   = $disk;
			WordPressStubState::$active_plugins = array_keys( $disk );
			$downloaded                         = false;
			$lock                               = new RecordingUpdaterLock();
			$res                                = $runner->deploy_plugin(
				'demo/demo.php',
				'ref',
				static function () use ( &$downloaded ): void {
					$downloaded = true;
				},
				new BranchDeploymentOptions( lock: $lock )
			);
			self::assertSame( array( Outcome::POLICY_BLOCKED, FailureReason::BASELINE_UNREADABLE, false, 0, 0, 1 ), array( $res['outcome'], $res['reason'], $downloaded, $lock->calls, $this->executes, WordPressStubState::$plugin_cache_clears ), $label );
		}

		$this->reset_state( $this->root . '/tmp' );
		WordPressStubState::$disk_plugins['demo/demo.php'] = array( 'Version' => '1.0.0' );
		$vanish_lock                                       = new class() extends WordPressUpdaterLock {
			public function run( callable $operation ): mixed {
				WordPressStubState::$disk_plugins = array();
				return $operation();
			}
		};

		$vanished = $runner->deploy_plugin( 'demo/demo.php', 'ref-2', $this->copy_zip( $this->zip_v2 ), new BranchDeploymentOptions( subdirectory: 'demo', lock: $vanish_lock ) );
		self::assertSame( array( Outcome::POLICY_BLOCKED, FailureReason::BASELINE_UNREADABLE, 0 ), array( $vanished['outcome'], $vanished['reason'], $this->executes ) );

		$this->reset_state( $this->root . '/tmp' );
		WordPressStubState::$cached_plugins = array( 'demo/demo.php' => array( 'Version' => '1.0.0' ) );
		WordPressStubState::$disk_plugins   = array( 'demo/demo.php' => array( 'Version' => '9.0.0' ) );
		$downgrade_lock                     = new RecordingUpdaterLock();
		$downgrade                          = $runner->deploy_plugin( 'demo/demo.php', 'ref-2', $this->copy_zip( $this->zip_v2 ), new BranchDeploymentOptions( subdirectory: 'demo', lock: $downgrade_lock ) );
		self::assertSame( array( Outcome::DOWNGRADE_BLOCKED, 0, 1 ), array( $downgrade['outcome'], $downgrade_lock->calls, WordPressStubState::$plugin_cache_clears ) );
	}

	public function test_multisite_network_active_continuity_and_switched_blog_refusal(): void {
		TestWorkspace::remove_tree( $this->root . '/plugins/demo' );
		$runner = $this->make_runner();

		$this->reset_state( $this->root . '/tmp' );
		WordPressStubState::$multisite = true;
		$install                       = $runner->deploy_plugin( 'demo', 'ref-ms-1', $this->copy_zip( $this->zip_v1 ), new BranchDeploymentOptions( operation: 'install', subdirectory: 'demo', lock: new RecordingUpdaterLock() ) );
		self::assertSame( array( Outcome::DEPLOYED, false ), array( $install['outcome'], is_plugin_active_for_network( 'demo/demo.php' ) ) );

		$this->reset_state( $this->root . '/tmp' );
		WordPressStubState::$multisite = true;
		$this->set_net_active          = true;
		self::assertSame( Outcome::ACTIVATION_STATE_CHANGED, $runner->deploy_plugin( 'demo', 'ref-ms-net', $this->copy_zip( $this->zip_v1 ), new BranchDeploymentOptions( operation: 'install', subdirectory: 'demo', lock: new RecordingUpdaterLock() ) )['outcome'] );

		$this->reset_state( $this->root . '/tmp' );
		WordPressStubState::$multisite                     = true;
		WordPressStubState::$disk_plugins['demo/demo.php'] = array( 'Version' => '1.0.0' );
		WordPressStubState::$network_active_plugins        = array( 'demo/demo.php' );
		$this->next_version                                = '2.0.0';
		$preserved = $runner->deploy_plugin( 'demo/demo.php', 'ref-ms-2', $this->copy_zip( $this->zip_v2 ), new BranchDeploymentOptions( subdirectory: 'demo', lock: new RecordingUpdaterLock() ) );
		self::assertSame( array( Outcome::DEPLOYED, true ), array( $preserved['outcome'], is_plugin_active_for_network( 'demo/demo.php' ) ) );

		$this->reset_state( $this->root . '/tmp' );
		WordPressStubState::$multisite                     = true;
		WordPressStubState::$disk_plugins['demo/demo.php'] = array( 'Version' => '1.0.0' );
		WordPressStubState::$active_plugins                = array( 'demo/demo.php' );
		WordPressStubState::$network_active_plugins        = array( 'demo/demo.php' );
		$this->set_net_active                              = false;
		$this->next_version                                = '2.0.0';
		self::assertSame( Outcome::ACTIVATION_STATE_CHANGED, $runner->deploy_plugin( 'demo/demo.php', 'ref-ms-flip', $this->copy_zip( $this->zip_v2 ), new BranchDeploymentOptions( subdirectory: 'demo', lock: new RecordingUpdaterLock() ) )['outcome'] );

		$this->reset_state( $this->root . '/tmp' );
		WordPressStubState::$multisite = true;
		WordPressStubState::$switched  = true;
		self::assertSame( Outcome::POLICY_BLOCKED, $runner->deploy_plugin( 'demo/demo.php', 'ref', static function (): void {} )['outcome'] );
	}

	public function test_file_mod_policy_empty_download_host_outcome_and_ambiguous_failure(): void {
		TestWorkspace::remove_tree( $this->root . '/plugins/demo' );
		$runner = $this->make_runner();
		$noop   = static function (): void {};

		$this->reset_state( $this->root . '/tmp' );
		WordPressStubState::$file_mods_allowed = false;
		self::assertSame( array( Outcome::POLICY_BLOCKED, 'ran_branch_updater' ), array( $runner->deploy_plugin( 'demo/demo.php', 'ref', $noop )['outcome'], WordPressStubState::$file_mod_context ) );

		$this->reset_state( $this->root . '/tmp' );
		$empty = $runner->deploy_plugin( 'demo', 'ref', $noop, new BranchDeploymentOptions( operation: 'install' ) );
		self::assertSame( array( Outcome::ARCHIVE_DOWNLOAD_FAILED, FailureReason::ZIP_INVALID ), array( $empty['outcome'], $empty['reason'] ) );

		$host_out = $runner->deploy_plugin( 'demo', 'ref', static fn (): never => throw BranchFailure::host_outcome( 'provider_rate_limited', null, 'http_429' ), new BranchDeploymentOptions( operation: 'install' ) );
		self::assertSame( array( 'provider_rate_limited', 'http_429' ), array( $host_out['outcome'], $host_out['detail'] ) );

		$caught = TestWorkspace::assert_throws(
			fn () => $runner->deploy_plugin( 'demo', 'ref', $this->copy_zip( $this->zip_v1 ), new BranchDeploymentOptions( operation: 'install', subdirectory: 'demo', lock: new RecordingUpdaterLock( BranchFailure::ambiguous( FailureReason::LOCK_STORAGE ) ) ) ),
			BranchFailure::class,
			'ambiguous BranchFailure escapes'
		);
		self::assertSame( array( true, FailureReason::LOCK_STORAGE ), array( $caught->ambiguous, $caught->reason ) );
	}

	public function test_disallow_file_mods_constant_and_context_override(): void {
		TestWorkspace::remove_tree( $this->root . '/plugins/demo' );
		$runner = $this->make_runner();
		$noop   = static function (): void {};

		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- WordPress defines DISALLOW_FILE_MODS.
		define( 'DISALLOW_FILE_MODS', true );
		$this->reset_state( $this->root . '/tmp' );
		self::assertSame( Outcome::POLICY_BLOCKED, $runner->deploy_plugin( 'demo/demo.php', 'ref', $noop )['outcome'] );

		WordPressStubState::$file_mods_allowed = true;
		$overridden                            = $runner->deploy_plugin( 'demo', 'ref', $noop, new BranchDeploymentOptions( operation: 'install' ) );
		self::assertSame( array( Outcome::ARCHIVE_DOWNLOAD_FAILED, 'ran_branch_updater' ), array( $overridden['outcome'], WordPressStubState::$file_mod_context ) );
	}

	private function reset_state( string $temp_dir ): void {
		WordPressStubState::reset( temp_dir: $temp_dir );
		$this->seen_dest      = null;
		$this->executes       = 0;
		$this->activate       = false;
		$this->set_net_active = null;
		$this->next_version   = '1.0.0';
		$this->next_file      = 'demo/demo.php';
	}

	/** @return Closure(string, int): void */
	private function copy_zip( string $source ): Closure {
		return function ( string $dest, int $max ) use ( $source ): void {
			unset( $max );
			$this->seen_dest = $dest;
			copy( $source, $dest );
		};
	}

	private function make_runner(): BranchDeploymentRunner {
		$root = $this->root;
		return new BranchDeploymentRunner(
			new WordPressCorePackageExecutor(
				function ( string $action, string $type, string $archive_path, ?object $offer ): mixed {
					unset( $offer );
					++$this->executes;
					$extra = array(
						'type'   => $type,
						'action' => $action,
					);
					if ( 'update' === $action ) {
						$extra['plugin'] = $this->next_file;
					}
					WordPressStubState::apply_filters( 'upgrader_pre_download', false, $archive_path, null, $extra );
					WordPressStubState::$disk_plugins[ $this->next_file ] = array( 'Version' => $this->next_version );
					if ( $this->activate ) {
						WordPressStubState::$active_plugins[] = $this->next_file;
					}
					if ( true === $this->set_net_active ) {
						WordPressStubState::$network_active_plugins[] = $this->next_file;
					} elseif ( false === $this->set_net_active ) {
						WordPressStubState::$network_active_plugins = array_values( array_filter( WordPressStubState::$network_active_plugins, fn ( string $entry ): bool => $this->next_file !== $entry ) );
					}
					WordPressStubState::do_action( 'upgrader_process_complete', new stdClass(), $extra );
					return true;
				}
			),
			$root . '/.maintenance',
			static fn ( BranchTarget $target ): string => $root . '/plugins/' . $target->slug
		);
	}
}
