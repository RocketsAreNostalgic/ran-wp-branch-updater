<?php
/**
 * Unit tests for BranchDeploymentRunner fault injection and failure-chain semantics.
 *
 * Covers pre-lock child-theme preflight, version incompatibility detail propagation,
 * host-outcome pass-through, restored-baseline classification, and ambiguous cleanup preservation.
 */

declare(strict_types=1);

namespace RAN\WPBranchUpdater\V1\Tests;

use Closure;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use RAN\WPBranchUpdater\V1\Archive\PreparedArchive;
use RAN\WPBranchUpdater\V1\Runtime\BranchDeploymentRunner;
use RAN\WPBranchUpdater\V1\Runtime\BranchFailure;
use RAN\WPBranchUpdater\V1\Runtime\BranchTarget;
use RAN\WPBranchUpdater\V1\Runtime\FailureReason;
use RAN\WPBranchUpdater\V1\Runtime\Outcome;
use RAN\WPBranchUpdater\V1\Tests\Support\ConfigurableBranchHost;
use RAN\WPBranchUpdater\V1\Tests\Support\TestWorkspace;
use RAN\WPBranchUpdater\V1\Tests\Support\WordPressStubState;
use RAN\WPBranchUpdater\V1\WordPress\WordPressCorePackageExecutor;
use RAN\WPBranchUpdater\V1\WordPress\WordPressUpdaterLock;
use RuntimeException;
use stdClass;
use Throwable;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
final class AdmittedRunnerTest extends TestCase {
	private ?TestWorkspace $workspace = null;
	private string $custody           = '';
	private string $plugins_dir       = '';
	private string $plugin_zip        = '';
	private string $missing_child_zip = '';
	private string $newer_php_zip     = '';
	private string $newer_wp_zip      = '';
	private BranchTarget $plugin_target;
	private BranchDeploymentRunner $runner;
	private int $executes = 0;

	#[Before]
	protected function set_up(): void {
		require_once __DIR__ . '/Support/wordpress-function-stubs.php';
		WordPressStubState::reset();

		$this->workspace   = TestWorkspace::create( 'ran-branch-runner-faults' );
		$this->custody     = $this->workspace->make_dir( 'custody' );
		$this->plugins_dir = $this->workspace->make_dir( 'plugins' );
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- WordPress defines WP_PLUGIN_DIR.
		define( 'WP_PLUGIN_DIR', $this->plugins_dir );

		$this->plugin_zip        = $this->workspace->make_zip( array( 'repository/demo/demo.php' => "<?php\n/*\nPlugin Name: Demo\nVersion: 1.2.3\n*/\n" ), 'plugin.zip' );
		$this->missing_child_zip = $this->workspace->make_zip( array( 'repository/demo/style.css' => "/*\nTheme Name: Child\nVersion: 1.2.3\nTemplate: missing-parent\n*/\n" ), 'child-missing.zip' );
		$this->newer_php_zip     = $this->workspace->make_zip( array( 'repository/demo/demo.php' => "<?php\n/*\nPlugin Name: Demo\nVersion: 1.2.3\nRequires PHP: 99.4\n*/\n" ), 'newer-php.zip' );
		$this->newer_wp_zip      = $this->workspace->make_zip( array( 'repository/demo/demo.php' => "<?php\n/*\nPlugin Name: Demo\nVersion: 1.2.3\nRequires at least: 99.1\n*/\n" ), 'newer-wp.zip' );
		$this->plugin_target     = new BranchTarget( 'plugin', 'demo', 'update', 'demo', 'demo/demo.php' );
		$this->executes          = 0;

		$plugins_dir  = $this->plugins_dir;
		$executor     = new WordPressCorePackageExecutor(
			function ( string $action, string $type, string $archive_path, ?object $offer ): mixed {
				unset( $offer );
				++$this->executes;
				$extra = array(
					'type'   => $type,
					'action' => $action,
				);
				if ( 'update' === $action ) {
					$extra[ $type ] = 'plugin' === $type ? 'demo/demo.php' : 'demo';
				}
				WordPressStubState::apply_filters( 'upgrader_pre_download', false, $archive_path, null, $extra );
				WordPressStubState::do_action( 'upgrader_process_complete', new stdClass(), $extra );
				return true;
			}
		);
		$this->runner = new BranchDeploymentRunner( $executor, $this->workspace->path( '.maintenance' ), static fn ( BranchTarget $target ): string => $plugins_dir . '/' . $target->slug );
	}

	#[After]
	protected function tear_down(): void {
		unset( $GLOBALS['wp_version'] );
		WordPressStubState::reset();
		$this->workspace?->cleanup();
		$this->workspace = null;
	}

	public function test_missing_child_theme_parent_fails_pre_lock_and_cleans_up(): void {
		$child_target = new BranchTarget( 'theme', 'demo', 'install', 'demo' );
		$child_host   = new ConfigurableBranchHost(
			$this->acquire_zip( $this->missing_child_zip, $child_target ),
			pre_lock: null,
			locked: null,
		);
		$outcome      = $this->runner->run( $child_target, $child_host );

		self::assertSame(
			array( Outcome::PREFLIGHT_FAILED, Outcome::PREFLIGHT_FAILED, FailureReason::CORE_INVALID_REQUEST, 'theme_parent_missing', 0, 0, 0, array() ),
			array( $outcome, $child_host->outcome, $child_host->reason, $child_host->detail, $child_host->lock_calls, $child_host->fence_calls, $this->executes, glob( $this->custody . '/*' ) )
		);
	}

	public function test_version_incompatibility_propagates_screened_detail_to_finish(): void {
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Isolated test fixture models WordPress $wp_version global.
		$GLOBALS['wp_version'] = '6.8';
		$plugin_target         = $this->plugin_target;
		$custody               = $this->custody;

		foreach ( array(
			array( $this->newer_php_zip, FailureReason::REQUIRES_NEWER_PHP, '99.4' ),
			array( $this->newer_wp_zip, FailureReason::REQUIRES_NEWER_WP, '99.1' ),
		) as [$compat_zip, $expected_reason, $expected_version_detail] ) {
			$compat_host = new ConfigurableBranchHost(
				static function () use ( $compat_zip, $plugin_target, $custody ): PreparedArchive {
					try {
						return PreparedArchive::download_and_validate(
							'abc123',
							static function ( string $dest, int $max ) use ( $compat_zip ): void {
								unset( $max );
								copy( $compat_zip, $dest );
							},
							$plugin_target,
							$custody
						);
					} catch ( BranchFailure $failure ) {
						// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Re-wraps typed BranchFailure enum/screened detail for host_outcome proof.
						throw BranchFailure::host_outcome( 'archive_integrity_failed', $failure->reason, $failure->detail, $failure );
					}
				}
			);
			$compat_out  = $this->runner->run( $plugin_target, $compat_host );
			self::assertSame(
				array( Outcome::ARCHIVE_INTEGRITY_FAILED, $expected_reason, $expected_version_detail, 0, 0 ),
				array( $compat_out, $compat_host->reason, $compat_host->detail, $compat_host->lock_calls, $compat_host->fence_calls ),
				$expected_reason->value . ':' . $expected_version_detail
			);
		}
	}

	public function test_pre_fence_host_outcomes_pass_through_and_post_fence_settles_as_interrupted(): void {
		foreach ( array( 'already_managed', 'deployment_file_mods_disabled', 'policy_forced_off', 'branch_selection_changed' ) as $host_code ) {
			$host = new ConfigurableBranchHost(
				$this->acquire_zip( $this->plugin_zip, $this->plugin_target ),
				policy_failure: BranchFailure::host_outcome( $host_code ),
			);
			$out  = $this->runner->run( $this->plugin_target, $host );
			self::assertSame( array( $host_code, $host_code, 1, 0 ), array( $out, $host->outcome, $host->finish_calls, $host->lock_calls ), $host_code );
		}

		$post_fence_host = new ConfigurableBranchHost(
			$this->acquire_zip( $this->plugin_zip, $this->plugin_target ),
			read_failures: array( 'installed' => BranchFailure::host_outcome( 'already_managed' ) ),
		);
		$post_fence_out  = $this->runner->run( $this->plugin_target, $post_fence_host );
		self::assertSame( array( Outcome::INTERRUPTED, 1 ), array( $post_fence_out, $post_fence_host->fence_calls ) );
	}

	public function test_restored_target_read_failure_and_reordered_snapshot_classification(): void {
		self::assertNotNull( $this->workspace );
		$plugins_dir   = $this->plugins_dir;
		$refuse_runner = new BranchDeploymentRunner(
			new WordPressCorePackageExecutor( static fn (): bool => false ),
			$this->workspace->path( '.maintenance' ),
			static fn ( BranchTarget $target ): string => $plugins_dir . '/' . $target->slug
		);

		$restored_throw_host = new ConfigurableBranchHost(
			$this->acquire_zip( $this->plugin_zip, $this->plugin_target ),
			read_failures: array( 'restored' => new RuntimeException( 'temporary facts read error' ) ),
		);
		self::assertSame(
			array( Outcome::RESTORATION_UNCERTAIN, FailureReason::BASELINE_UNREADABLE ),
			array( $refuse_runner->run( $this->plugin_target, $restored_throw_host ), $restored_throw_host->reason )
		);

		$restored_ambig_host = new ConfigurableBranchHost(
			$this->acquire_zip( $this->plugin_zip, $this->plugin_target ),
			read_failures: array( 'restored' => new RuntimeException( 'wrapped read failure', 0, BranchFailure::ambiguous( FailureReason::DURABILITY_UNCERTAIN ) ) ),
		);
		$caught_ambig        = TestWorkspace::assert_throws(
			fn () => $refuse_runner->run( $this->plugin_target, $restored_ambig_host ),
			BranchFailure::class,
			'wrapped ambiguous throw in read_target(restored) escapes'
		);
		self::assertSame( array( true, FailureReason::DURABILITY_UNCERTAIN, 0 ), array( $caught_ambig->ambiguous, $caught_ambig->reason, $restored_ambig_host->finish_calls ) );

		$reordered_restored_host = new ConfigurableBranchHost(
			$this->acquire_zip( $this->plugin_zip, $this->plugin_target ),
			locked: array(
				'identifier' => 'demo/demo.php',
				'version'    => '1.0.0',
				'active'     => false,
			),
			restored: array(
				'active'     => false,
				'version'    => '1.0.0',
				'identifier' => 'demo/demo.php',
			),
		);
		self::assertSame(
			array( Outcome::UPGRADER_FAILED, FailureReason::CORE_WORDPRESS_REFUSED ),
			array( $refuse_runner->run( $this->plugin_target, $reordered_restored_host ), $reordered_restored_host->reason )
		);
	}

	public function test_wrapped_ambiguous_failures_escape_intact_and_preserve_cleanup_failed(): void {
		foreach ( array(
			'host_outcome wrapping ambiguous'        => array( BranchFailure::host_outcome( 'provider_failed', FailureReason::ZIP_INVALID, null, BranchFailure::ambiguous( FailureReason::LOCK_STORAGE, 'wrapped db down' ) ), FailureReason::LOCK_STORAGE, false ),
			'CLEANUP_ALSO_FAILED wrapping ambiguous' => array( new BranchFailure( 'cleanup failed', FailureReason::CLEANUP_ALSO_FAILED, null, null, false, true, BranchFailure::ambiguous( FailureReason::LOCK_RELEASE, 'release lost' ) ), FailureReason::LOCK_RELEASE, true ),
		) as $wrap_label => [$wrapped_failure, $expected_reason, $expect_cleanup_failed] ) {
			$wrap_host   = new ConfigurableBranchHost(
				$this->acquire_zip( $this->plugin_zip, $this->plugin_target ),
				lock_failure: $wrapped_failure,
			);
			$caught_wrap = TestWorkspace::assert_throws(
				fn () => $this->runner->run( $this->plugin_target, $wrap_host ),
				BranchFailure::class,
				'wrapped ambiguous failure escapes: ' . $wrap_label
			);
			self::assertSame( array( true, $expected_reason, 0 ), array( $caught_wrap->ambiguous, $caught_wrap->reason, $wrap_host->finish_calls ), $wrap_label );
			if ( $expect_cleanup_failed ) {
				self::assertTrue( $caught_wrap->cleanup_failed, $wrap_label );
			}
		}

		$finish_ambig_host = new ConfigurableBranchHost(
			$this->acquire_zip( $this->plugin_zip, $this->plugin_target ),
			lock: $this->make_tamper_lock(),
			finish_failure: new RuntimeException( 'db wrapper', 0, BranchFailure::ambiguous( FailureReason::DURABILITY_UNCERTAIN, 'finish lost' ) ),
		);
		$caught_finish     = TestWorkspace::assert_throws(
			fn () => $this->runner->run( $this->plugin_target, $finish_ambig_host ),
			BranchFailure::class,
			'wrapped ambiguous failure thrown by finish() escapes'
		);
		self::assertSame( array( true, FailureReason::DURABILITY_UNCERTAIN, true ), array( $caught_finish->ambiguous, $caught_finish->reason, $caught_finish->cleanup_failed ) );
		$this->reset_custody();

		$tamper_ambig_host = new ConfigurableBranchHost(
			$this->acquire_zip( $this->plugin_zip, $this->plugin_target ),
			lock: $this->make_tamper_lock( BranchFailure::ambiguous( FailureReason::LOCK_STORAGE, 'db down' ) ),
		);
		$escaped_ambig     = TestWorkspace::assert_throws(
			fn () => $this->runner->run( $this->plugin_target, $tamper_ambig_host ),
			BranchFailure::class,
			'ambiguous lock failure escapes'
		);
		self::assertSame( array( true, FailureReason::LOCK_STORAGE, true, 0 ), array( $escaped_ambig->ambiguous, $escaped_ambig->reason, $escaped_ambig->cleanup_failed, $tamper_ambig_host->finish_calls ) );
		$this->reset_custody();
	}

	public function test_pre_lock_head_failure_lock_contention_empty_download_and_download_identity_tamper(): void {
		$head_fail_host = new ConfigurableBranchHost(
			$this->acquire_zip( $this->plugin_zip, $this->plugin_target ),
			head_failure: BranchFailure::host_outcome( 'stale_event' ),
		);
		self::assertSame(
			array( 'stale_event', 1, 0, array() ),
			array( $this->runner->run( $this->plugin_target, $head_fail_host ), $head_fail_host->verify_calls, $head_fail_host->lock_calls, glob( $this->custody . '/*' ) )
		);

		$lock_fail_host = new ConfigurableBranchHost(
			$this->acquire_zip( $this->plugin_zip, $this->plugin_target ),
			lock_failure: new BranchFailure( 'held', FailureReason::LOCK_HELD ),
		);
		self::assertSame(
			array( Outcome::LOCK_UNAVAILABLE, FailureReason::LOCK_HELD, 1 ),
			array( $this->runner->run( $this->plugin_target, $lock_fail_host ), $lock_fail_host->reason, $lock_fail_host->finish_calls )
		);

		$plugin_target       = $this->plugin_target;
		$custody             = $this->custody;
		$plugin_zip          = $this->plugin_zip;
		$empty_download_host = new ConfigurableBranchHost(
			static fn (): PreparedArchive => PreparedArchive::download_and_validate(
				'abc123',
				static function ( string $dest, int $max ): void {
					unset( $dest, $max );
				},
				$plugin_target,
				$custody
			)
		);
		self::assertSame(
			array( Outcome::ARCHIVE_DOWNLOAD_FAILED, Outcome::ARCHIVE_DOWNLOAD_FAILED, FailureReason::ZIP_INVALID, null, false, 0, 0, array() ),
			array( $this->runner->run( $plugin_target, $empty_download_host ), $empty_download_host->outcome, $empty_download_host->reason, $empty_download_host->detail, $empty_download_host->cleanup_failed, $empty_download_host->lock_calls, $empty_download_host->fence_calls, glob( $custody . '/*' ) )
		);

		$tampered_download_path = '';
		$tamper_download_host   = new ConfigurableBranchHost(
			static function () use ( $plugin_zip, $plugin_target, $custody, &$tampered_download_path ): PreparedArchive {
				return PreparedArchive::download_and_validate(
					'abc123',
					static function ( string $dest, int $max ) use ( $plugin_zip, &$tampered_download_path ): void {
						unset( $max );
						$tampered_download_path = $dest;
						// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Simulate file replacement during acquisition.
						unlink( $dest );
						copy( $plugin_zip, $dest );
					},
					$plugin_target,
					$custody
				);
			}
		);
		$tamper_download_out    = $this->runner->run( $plugin_target, $tamper_download_host );
		self::assertSame(
			array( Outcome::ARCHIVE_INTEGRITY_FAILED, Outcome::ARCHIVE_INTEGRITY_FAILED, FailureReason::ARCHIVE_CUSTODY_CHANGED, 'identity', true, true, 0, 0 ),
			array( $tamper_download_out, $tamper_download_host->outcome, $tamper_download_host->reason, $tamper_download_host->detail, $tamper_download_host->cleanup_failed, '' !== $tampered_download_path && is_file( $tampered_download_path ), $tamper_download_host->lock_calls, $tamper_download_host->fence_calls )
		);
	}

	public function test_reasonless_host_outcome_precedence_cleanup_wrapping_and_ambiguous_escape(): void {
		$plugin_target     = $this->plugin_target;
		$custody           = $this->custody;
		$plugin_zip        = $this->plugin_zip;
		$wrapped_host_path = '';
		$wrapped_host      = new ConfigurableBranchHost(
			static function () use ( $plugin_zip, $plugin_target, $custody, &$wrapped_host_path ): PreparedArchive {
				return PreparedArchive::download_and_validate(
					'abc123',
					static function ( string $dest, int $max ) use ( $plugin_zip, &$wrapped_host_path ): void {
						unset( $max );
						$wrapped_host_path = $dest;
						// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Simulate replacement so cleanup fails around host_outcome throw.
						unlink( $dest );
						copy( $plugin_zip, $dest );
						throw BranchFailure::host_outcome( 'provider_rate_limited' );
					},
					$plugin_target,
					$custody
				);
			}
		);
		$wrapped_host_out  = $this->runner->run( $plugin_target, $wrapped_host );
		self::assertSame(
			array( 'provider_rate_limited', 'provider_rate_limited', FailureReason::CLEANUP_ALSO_FAILED, null, true, true, 1, 0 ),
			array( $wrapped_host_out, $wrapped_host->outcome, $wrapped_host->reason, $wrapped_host->detail, $wrapped_host->cleanup_failed, '' !== $wrapped_host_path && is_file( $wrapped_host_path ), $wrapped_host->finish_calls, $wrapped_host->lock_calls )
		);

		$outer_inner_host = new ConfigurableBranchHost(
			$this->acquire_zip( $plugin_zip, $plugin_target ),
			policy_failure: BranchFailure::host_outcome( 'outer_code', null, null, BranchFailure::host_outcome( 'inner_code', FailureReason::ZIP_INVALID ) ),
		);
		self::assertSame(
			array( 'outer_code', 'outer_code', FailureReason::ZIP_INVALID, 1 ),
			array( $this->runner->run( $plugin_target, $outer_inner_host ), $outer_inner_host->outcome, $outer_inner_host->reason, $outer_inner_host->finish_calls )
		);

		foreach ( array(
			'cleanup -> host_outcome -> inner' => new BranchFailure(
				'cleanup failed',
				FailureReason::CLEANUP_ALSO_FAILED,
				null,
				null,
				false,
				true,
				BranchFailure::host_outcome( 'outer_code', null, null, new BranchFailure( 'bad header', FailureReason::HEADER_UNREADABLE, null, 'Plugin Name' ) )
			),
			'host_outcome -> cleanup -> inner' => BranchFailure::host_outcome(
				'outer_code',
				null,
				null,
				new BranchFailure( 'cleanup failed', FailureReason::CLEANUP_ALSO_FAILED, null, null, false, true, new BranchFailure( 'bad header', FailureReason::HEADER_UNREADABLE, null, 'Plugin Name' ) )
			),
		) as $chain_label => $chained_failure ) {
			$chain_host = new ConfigurableBranchHost(
				$this->acquire_zip( $plugin_zip, $plugin_target ),
				acquire_failure: $chained_failure,
			);
			self::assertSame(
				array( 'outer_code', 'outer_code', FailureReason::HEADER_UNREADABLE, 'Plugin Name', true, 1 ),
				array( $this->runner->run( $plugin_target, $chain_host ), $chain_host->outcome, $chain_host->reason, $chain_host->detail, $chain_host->cleanup_failed, $chain_host->finish_calls ),
				$chain_label
			);
		}

		$detail_only_host = new ConfigurableBranchHost(
			$this->acquire_zip( $plugin_zip, $plugin_target ),
			policy_failure: BranchFailure::host_outcome( 'outer_code', null, 'http_429', BranchFailure::host_outcome( 'inner_code' ) ),
		);
		self::assertSame(
			array( 'outer_code', 'outer_code', null, 'http_429', 1 ),
			array( $this->runner->run( $plugin_target, $detail_only_host ), $detail_only_host->outcome, $detail_only_host->reason, $detail_only_host->detail, $detail_only_host->finish_calls )
		);

		$reasonless_ambig_host = new ConfigurableBranchHost(
			$this->acquire_zip( $plugin_zip, $plugin_target ),
			lock_failure: BranchFailure::host_outcome( 'outer_code', null, null, BranchFailure::ambiguous( FailureReason::LOCK_STORAGE, 'wrapped db down' ) ),
		);
		$caught_reasonless_amb = TestWorkspace::assert_throws(
			fn () => $this->runner->run( $plugin_target, $reasonless_ambig_host ),
			BranchFailure::class,
			'reason-less outer host_outcome wrapping ambiguous escapes'
		);
		self::assertSame( array( true, FailureReason::LOCK_STORAGE, 0 ), array( $caught_reasonless_amb->ambiguous, $caught_reasonless_amb->reason, $reasonless_ambig_host->finish_calls ) );
	}

	/** @return Closure(): PreparedArchive */
	private function acquire_zip( string $fixture, BranchTarget $target ): Closure {
		$custody = $this->custody;
		return static fn (): PreparedArchive => PreparedArchive::download_and_validate(
			'abc123',
			static function ( string $dest, int $max ) use ( $fixture ): void {
				unset( $max );
				copy( $fixture, $dest );
			},
			$target,
			$custody
		);
	}

	private function make_tamper_lock( ?Throwable $failure = null ): WordPressUpdaterLock {
		$custody = $this->custody;
		return new class( $custody, $failure ) extends WordPressUpdaterLock {
			public function __construct( private string $custody, private ?Throwable $failure ) {}

			public function run( callable $operation ): mixed {
				$entries = glob( $this->custody . '/*' );
				foreach ( is_array( $entries ) ? $entries : array() as $staged ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Tamper staged archive so cleanup fails before finish() or alongside ambiguous lock failure.
					file_put_contents( $staged, 'tampered' );
				}
				if ( null !== $this->failure ) {
					throw $this->failure;
				}
				return $operation();
			}
		};
	}

	private function reset_custody(): void {
		self::assertNotNull( $this->workspace );
		TestWorkspace::remove_tree( $this->custody );
		$this->workspace->make_dir( 'custody' );
	}
}
