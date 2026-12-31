<?php
/**
 * Unit tests for BranchDeploymentRunner::deploy_theme().
 *
 * Covers stylesheet containment, theme-cache refresh, missing-target refusal, Multisite
 * allowedthemes continuity, custom-host defense-in-depth, and file-mod policy.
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
use RAN\WPBranchUpdater\V1\Tests\Support\ConfigurableBranchHost;
use RAN\WPBranchUpdater\V1\Tests\Support\RecordingUpdaterLock;
use RAN\WPBranchUpdater\V1\Tests\Support\TestWorkspace;
use RAN\WPBranchUpdater\V1\Tests\Support\WordPressStubState;
use RAN\WPBranchUpdater\V1\WordPress\WordPressCorePackageExecutor;
use RAN\WPBranchUpdater\V1\WordPress\WordPressUpdaterLock;
use stdClass;
use WP_Error;
use WP_Theme;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
final class RunnerEntrypointsThemeTest extends TestCase {
	private ?TestWorkspace $workspace = null;
	private string $root              = '';
	private string $zip_v1            = '';
	private string $zip_v2            = '';
	private ?string $seen_dest        = null;
	private bool $fail_exec           = false;
	private ?bool $set_net_allow      = null;
	private int $executes             = 0;
	private string $next_version      = '1.0.0';

	#[Before]
	protected function set_up(): void {
		require_once __DIR__ . '/Support/wordpress-function-stubs.php';

		$this->workspace = TestWorkspace::create( 'ran-branch-entrypoints-theme' );
		$this->root      = $this->workspace->root();
		foreach ( array( 'tmp', 'themes/demo', 'themes-demo', 'outside' ) as $dir ) {
			$this->workspace->make_dir( $dir );
		}
		$this->workspace->write_file( 'outside/style.css', "/* Theme Name: Outside */\n" );
		symlink( $this->root . '/outside', $this->root . '/themes/linked' );
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- WordPress defines WP_CONTENT_DIR for theme-root fallback.
		define( 'WP_CONTENT_DIR', $this->root );

		$this->zip_v1 = $this->workspace->make_zip( array( 'repository/demo/style.css' => "/*\nTheme Name: Demo\nVersion: 1.0.0\n*/\n" ), 't1.zip' );
		$this->zip_v2 = $this->workspace->make_zip( array( 'repository/demo/style.css' => "/*\nTheme Name: Demo\nVersion: 2.0.0\n*/\n" ), 't2.zip' );
		$this->reset_state( $this->root . '/themes', $this->root . '/tmp' );
	}

	#[After]
	protected function tear_down(): void {
		WordPressStubState::reset();
		$this->workspace?->cleanup();
		$this->workspace = null;
	}

	public function test_update_uses_default_staging_dir_normalizes_style_css_and_falls_back_to_wp_content_dir(): void {
		self::assertNotNull( $this->workspace );
		$runner = $this->make_runner();

		$this->reset_state( $this->root . '/themes', $this->root . '/tmp/' );
		WordPressStubState::$disk_themes['demo'] = '1.0.0';
		WordPressStubState::$template            = 'demo';
		$this->next_version                      = '2.0.0';
		$lock                                    = new RecordingUpdaterLock();
		$res                                     = $runner->deploy_theme( 'demo', 'ref-2', $this->copy_zip( $this->zip_v2 ), new BranchDeploymentOptions( subdirectory: 'demo', lock: $lock ) );

		self::assertSame(
			array( Outcome::DEPLOYED, null, false, '2.0.0', 1 ),
			array( $res['outcome'], $res['reason'], $res['cleanup_failed'], WordPressStubState::theme_version( 'demo' ), $lock->calls )
		);
		self::assertIsString( $this->seen_dest );
		self::assertMatchesRegularExpression( '/\A' . preg_quote( realpath( $this->root . '/tmp' ) . DIRECTORY_SEPARATOR . 'ran-branch-updater-', '/' ) . '[0-9a-f]{32}' . preg_quote( DIRECTORY_SEPARATOR, '/' ) . '/', $this->seen_dest );
		self::assertDirectoryDoesNotExist( dirname( $this->seen_dest ) );

		$style_css = $this->workspace->write_file( 'themes/demo/style.css', "/* Theme Name: Demo */\n" );
		self::assertSame( Outcome::DEPLOYED, $runner->deploy_theme( $style_css, 'ref-style', $this->copy_zip( $this->zip_v2 ), new BranchDeploymentOptions( subdirectory: 'demo', lock: new RecordingUpdaterLock() ) )['outcome'] );

		WordPressStubState::$theme_root = '';
		self::assertSame( Outcome::DEPLOYED, $runner->deploy_theme( $style_css, 'ref-fallback', $this->copy_zip( $this->zip_v2 ), new BranchDeploymentOptions( subdirectory: 'demo', lock: new RecordingUpdaterLock() ) )['outcome'] );
	}

	public function test_install_stays_inactive(): void {
		TestWorkspace::remove_tree( $this->root . '/themes/demo' );
		$this->reset_state( $this->root . '/themes', $this->root . '/tmp' );

		$res = $this->make_runner()->deploy_theme( 'demo', 'ref-1', $this->copy_zip( $this->zip_v1 ), new BranchDeploymentOptions( operation: 'install', subdirectory: 'demo', lock: new RecordingUpdaterLock() ) );
		self::assertSame( array( Outcome::DEPLOYED, 'default-theme' ), array( $res['outcome'], get_stylesheet() ) );
	}

	public function test_rejects_invalid_stylesheet_paths_and_options(): void {
		$runner = $this->make_runner();
		$noop   = static function (): void {};

		foreach ( array(
			'outside theme root'      => static fn () => $runner->deploy_theme( '/tmp/demo/style.css', 'ref', $noop ),
			'sibling prefix boundary' => fn () => $runner->deploy_theme( $this->root . '/themes-demo/style.css', 'ref', $noop ),
			'symlink escape'          => fn () => $runner->deploy_theme( $this->root . '/themes/linked/style.css', 'ref', $noop ),
			'non-style.css file'      => fn () => $runner->deploy_theme( $this->root . '/themes/demo/index.php', 'ref', $noop ),
			'nested style.css'        => fn () => $runner->deploy_theme( $this->root . '/themes/demo/sub/style.css', 'ref', $noop ),
			'dotdot traversal'        => fn () => $runner->deploy_theme( $this->root . '/themes/demo/../demo/style.css', 'ref', $noop ),
			'relative slash path'     => static fn () => $runner->deploy_theme( 'demo/style.css', 'ref', $noop ),
			'invalid operation'       => static fn () => $runner->deploy_theme( 'demo', 'ref', $noop, new BranchDeploymentOptions( operation: 'remove' ) ),
			'empty staging dir'       => static fn () => $runner->deploy_theme( 'demo', 'ref', $noop, new BranchDeploymentOptions( staging_directory: '' ) ),
			'max bytes zero'          => static fn () => $runner->deploy_theme( 'demo', 'ref', $noop, new BranchDeploymentOptions( maximum_artifact_bytes: 0 ) ),
		) as $label => $call ) {
			try {
				$call();
				self::fail( 'Expected InvalidArgumentException: ' . $label );
			} catch ( InvalidArgumentException ) {
				$this->addToAssertionCount( 1 );
			}
		}
	}

	public function test_refuses_missing_installed_theme_on_update_and_refreshes_stale_cache(): void {
		TestWorkspace::remove_tree( $this->root . '/themes/demo' );
		$runner = $this->make_runner();

		$this->reset_state( $this->root . '/themes', $this->root . '/tmp' );
		$downloaded = false;
		$lock       = new RecordingUpdaterLock();
		$missing    = $runner->deploy_theme(
			'demo',
			'ref',
			static function () use ( &$downloaded ): void {
				$downloaded = true;
			},
			new BranchDeploymentOptions( lock: $lock )
		);
		self::assertSame( array( Outcome::POLICY_BLOCKED, FailureReason::BASELINE_UNREADABLE, false, 0, 0 ), array( $missing['outcome'], $missing['reason'], $downloaded, $lock->calls, $this->executes ) );

		WordPressStubState::$disk_themes['demo'] = '1.0.0';
		$vanish_lock                             = new class() extends WordPressUpdaterLock {
			public function run( callable $operation ): mixed {
				WordPressStubState::$disk_themes = array();
				return $operation();
			}
		};

		$vanished = $runner->deploy_theme( 'demo', 'ref-2', $this->copy_zip( $this->zip_v2 ), new BranchDeploymentOptions( subdirectory: 'demo', lock: $vanish_lock ) );
		self::assertSame( array( Outcome::POLICY_BLOCKED, FailureReason::BASELINE_UNREADABLE, 0 ), array( $vanished['outcome'], $vanished['reason'], $this->executes ) );

		$this->reset_state( $this->root . '/themes', $this->root . '/tmp' );
		WP_Theme::$themes                        = array( 'demo' => '1.0.0' );
		WordPressStubState::$disk_themes['demo'] = '9.0.0';
		$downgrade_lock                          = new RecordingUpdaterLock();
		$downgrade                               = $runner->deploy_theme( 'demo', 'ref-2', $this->copy_zip( $this->zip_v2 ), new BranchDeploymentOptions( subdirectory: 'demo', lock: $downgrade_lock ) );
		self::assertSame( array( Outcome::DOWNGRADE_BLOCKED, 0, 1 ), array( $downgrade['outcome'], $downgrade_lock->calls, WordPressStubState::$theme_cache_clears ) );
	}

	public function test_multisite_allowedthemes_continuity_failure_rollback_and_switched_refusal(): void {
		TestWorkspace::remove_tree( $this->root . '/themes/demo' );
		$runner = $this->make_runner();

		$this->reset_state( $this->root . '/themes', $this->root . '/tmp' );
		WordPressStubState::$multisite     = true;
		WP_Theme::$network_allowed['demo'] = true;
		self::assertSame( Outcome::DEPLOYED, $runner->deploy_theme( 'demo', 'ref-ms-stale', $this->copy_zip( $this->zip_v1 ), new BranchDeploymentOptions( operation: 'install', subdirectory: 'demo', lock: new RecordingUpdaterLock() ) )['outcome'] );

		$this->reset_state( $this->root . '/themes', $this->root . '/tmp' );
		WordPressStubState::$multisite = true;
		$this->set_net_allow           = true;
		self::assertSame( Outcome::ACTIVATION_STATE_CHANGED, $runner->deploy_theme( 'demo', 'ref-ms-new-allow', $this->copy_zip( $this->zip_v1 ), new BranchDeploymentOptions( operation: 'install', subdirectory: 'demo', lock: new RecordingUpdaterLock() ) )['outcome'] );

		$this->reset_state( $this->root . '/themes', $this->root . '/tmp' );
		WordPressStubState::$multisite           = true;
		WordPressStubState::$disk_themes['demo'] = '1.0.0';
		WP_Theme::$network_allowed['demo']       = true;
		$this->next_version                      = '2.0.0';
		self::assertSame( Outcome::DEPLOYED, $runner->deploy_theme( 'demo', 'ref-ms-upd', $this->copy_zip( $this->zip_v2 ), new BranchDeploymentOptions( subdirectory: 'demo', lock: new RecordingUpdaterLock() ) )['outcome'] );

		$this->reset_state( $this->root . '/themes', $this->root . '/tmp' );
		WordPressStubState::$multisite           = true;
		WordPressStubState::$disk_themes['demo'] = '1.0.0';
		WP_Theme::$network_allowed['demo']       = true;
		$this->set_net_allow                     = false;
		$this->next_version                      = '2.0.0';
		self::assertSame( Outcome::ACTIVATION_STATE_CHANGED, $runner->deploy_theme( 'demo', 'ref-ms-drop', $this->copy_zip( $this->zip_v2 ), new BranchDeploymentOptions( subdirectory: 'demo', lock: new RecordingUpdaterLock() ) )['outcome'] );

		$this->reset_state( $this->root . '/themes', $this->root . '/tmp' );
		WordPressStubState::$multisite           = true;
		WordPressStubState::$disk_themes['demo'] = '1.0.0';
		WP_Theme::$network_allowed['demo']       = true;
		$this->set_net_allow                     = false;
		$this->fail_exec                         = true;
		$failed                                  = $runner->deploy_theme( 'demo', 'ref-ms-fail-flip', $this->copy_zip( $this->zip_v2 ), new BranchDeploymentOptions( subdirectory: 'demo', lock: new RecordingUpdaterLock() ) );
		self::assertSame( array( Outcome::RESTORATION_UNCERTAIN, FailureReason::BASELINE_CHANGED ), array( $failed['outcome'], $failed['reason'] ) );

		$this->reset_state( $this->root . '/themes', $this->root . '/tmp' );
		WordPressStubState::$multisite = true;
		WordPressStubState::$switched  = true;
		self::assertSame( Outcome::POLICY_BLOCKED, $runner->deploy_theme( 'demo', 'ref', static function (): void {} )['outcome'] );
	}

	public function test_custom_branch_host_defense_in_depth_and_network_active_contracts(): void {
		TestWorkspace::remove_tree( $this->root . '/themes/demo' );
		$runner = $this->make_runner();
		$t_ins  = new BranchTarget( 'theme', 'demo', 'install', 'demo' );

		$this->reset_state( $this->root . '/themes', $this->root . '/tmp' );
		WordPressStubState::$multisite = true;
		$switched_host                 = new ConfigurableBranchHost(
			PreparedArchive::download_and_validate( 'ref-ms-sw', $this->copy_zip( $this->zip_v1 ), $t_ins, $this->root . '/tmp' ),
			read_target: static fn (): ?array => null,
			lock: new class() extends WordPressUpdaterLock {
				public function run( callable $operation ): mixed {
					WordPressStubState::$switched = true;
					return $operation();
				}
			},
		);
		self::assertSame( array( Outcome::POLICY_BLOCKED, 0, 0 ), array( $runner->run( $t_ins, $switched_host ), $switched_host->fence_calls, $this->executes ) );

		$this->reset_state( $this->root . '/themes', $this->root . '/tmp' );
		WordPressStubState::$multisite     = true;
		WP_Theme::$network_allowed['demo'] = true;
		$legacy_host                       = new ConfigurableBranchHost(
			PreparedArchive::download_and_validate( 'ref-ms-leg', $this->copy_zip( $this->zip_v1 ), $t_ins, $this->root . '/tmp' ),
			read_target: static fn ( string $phase ): ?array => 'installed' === $phase ? array(
				'identifier' => 'demo',
				'version'    => '1.0.0',
				'active'     => false,
			) : null,
		);
		self::assertSame( Outcome::DEPLOYED, $runner->run( $t_ins, $legacy_host ) );

		$this->reset_state( $this->root . '/themes', $this->root . '/tmp' );
		WordPressStubState::$multisite = true;
		$t_upd                         = new BranchTarget( 'theme', 'demo', 'update', 'demo', 'demo' );
		$asymmetric_host               = new ConfigurableBranchHost(
			PreparedArchive::download_and_validate( 'ref-ms-asy', $this->copy_zip( $this->zip_v2 ), $t_upd, $this->root . '/tmp' ),
			read_target: static fn ( string $phase ): array => 'installed' === $phase ? array(
				'identifier' => 'demo',
				'version'    => '2.0.0',
				'active'     => false,
			) : array(
				'identifier'     => 'demo',
				'version'        => '1.0.0',
				'active'         => false,
				'network_active' => false,
			),
		);
		self::assertSame( Outcome::ACTIVATION_STATE_CHANGED, $runner->run( $t_upd, $asymmetric_host ) );
	}

	public function test_file_mod_policy_empty_download_host_outcome_and_ambiguous_failure(): void {
		TestWorkspace::remove_tree( $this->root . '/themes/demo' );
		$runner = $this->make_runner();
		$noop   = static function (): void {};

		$this->reset_state( $this->root . '/themes', $this->root . '/tmp' );
		WordPressStubState::$file_mods_allowed = false;
		self::assertSame( array( Outcome::POLICY_BLOCKED, 'ran_branch_updater' ), array( $runner->deploy_theme( 'demo', 'ref', $noop )['outcome'], WordPressStubState::$file_mod_context ) );

		$this->reset_state( $this->root . '/themes', $this->root . '/tmp' );
		$empty = $runner->deploy_theme( 'demo', 'ref', $noop, new BranchDeploymentOptions( operation: 'install' ) );
		self::assertSame( array( Outcome::ARCHIVE_DOWNLOAD_FAILED, FailureReason::ZIP_INVALID ), array( $empty['outcome'], $empty['reason'] ) );

		self::assertSame( 'provider_rate_limited', $runner->deploy_theme( 'demo', 'ref', static fn (): never => throw BranchFailure::host_outcome( 'provider_rate_limited' ), new BranchDeploymentOptions( operation: 'install' ) )['outcome'] );

		$caught = TestWorkspace::assert_throws(
			fn () => $runner->deploy_theme( 'demo', 'ref', $this->copy_zip( $this->zip_v1 ), new BranchDeploymentOptions( operation: 'install', subdirectory: 'demo', lock: new RecordingUpdaterLock( BranchFailure::ambiguous( FailureReason::LOCK_STORAGE ) ) ) ),
			BranchFailure::class,
			'ambiguous BranchFailure escapes'
		);
		self::assertSame( array( true, FailureReason::LOCK_STORAGE ), array( $caught->ambiguous, $caught->reason ) );
	}

	public function test_disallow_file_mods_constant_and_context_override(): void {
		TestWorkspace::remove_tree( $this->root . '/themes/demo' );
		$runner = $this->make_runner();
		$noop   = static function (): void {};

		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- WordPress defines DISALLOW_FILE_MODS.
		define( 'DISALLOW_FILE_MODS', true );
		$this->reset_state( $this->root . '/themes', $this->root . '/tmp' );
		self::assertSame( Outcome::POLICY_BLOCKED, $runner->deploy_theme( 'demo', 'ref', $noop )['outcome'] );

		WordPressStubState::$file_mods_allowed = true;
		$overridden                            = $runner->deploy_theme( 'demo', 'ref', $noop, new BranchDeploymentOptions( operation: 'install' ) );
		self::assertSame( array( Outcome::ARCHIVE_DOWNLOAD_FAILED, 'ran_branch_updater' ), array( $overridden['outcome'], WordPressStubState::$file_mod_context ) );
	}

	private function reset_state( string $theme_root, string $temp_dir ): void {
		WordPressStubState::reset( $theme_root, $temp_dir );
		$this->seen_dest     = null;
		$this->fail_exec     = false;
		$this->set_net_allow = null;
		$this->executes      = 0;
		$this->next_version  = '1.0.0';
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
						$extra['theme'] = 'demo';
					}
					WordPressStubState::apply_filters( 'upgrader_pre_download', false, $archive_path, null, $extra );
					if ( null !== $this->set_net_allow ) {
						WP_Theme::$network_allowed['demo'] = $this->set_net_allow;
					}
					if ( $this->fail_exec ) {
						return new WP_Error( 'copy_failed', 'simulated upgrader failure' );
					}
					WordPressStubState::$disk_themes['demo'] = $this->next_version;
					WordPressStubState::do_action( 'upgrader_process_complete', new stdClass(), $extra );
					return true;
				}
			),
			$root . '/.maintenance',
			static fn ( BranchTarget $target ): string => $root . '/themes/' . $target->slug
		);
	}
}
