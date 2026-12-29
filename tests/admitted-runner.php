<?php
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Standalone process-local variables never enter WordPress runtime; declarations remain checked.
/**
 * Standalone fault-injection proofs for BranchDeploymentRunner.
 *
 * Covers pre-lock child-theme preflight, version incompatibility detail propagation,
 * host-outcome pass-through, restored-baseline classification, and ambiguous cleanup preservation.
 */

declare(strict_types=1);

require dirname( __DIR__ ) . '/vendor/autoload.php';
require_once __DIR__ . '/Support/WordPressErrorStub.php';
require_once __DIR__ . '/Support/WordPressThemeStub.php';

use RAN\WPBranchUpdater\V1\Archive\PreparedArchive;
use RAN\WPBranchUpdater\V1\Runtime\BranchDeploymentRunner;
use RAN\WPBranchUpdater\V1\Runtime\BranchFailure;
use RAN\WPBranchUpdater\V1\Runtime\BranchTarget;
use RAN\WPBranchUpdater\V1\Runtime\FailureReason;
use RAN\WPBranchUpdater\V1\Runtime\Outcome;
use RAN\WPBranchUpdater\V1\Tests\Support\ConfigurableBranchHost;
use RAN\WPBranchUpdater\V1\Tests\Support\TestWorkspace;
use RAN\WPBranchUpdater\V1\WordPress\WordPressCorePackageExecutor;
use RAN\WPBranchUpdater\V1\WordPress\WordPressUpdaterLock;

final class RAN_WP_Branch_Updater_RunnerHooks {
	/** @var array<string,callable> */
	public static array $filters = array();
	/** @var array<string,callable> */
	public static array $actions = array();
	public static int $executes  = 0;
	public static function executes(): int {
		return self::$executes;
	}
}

// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound, Generic.CodeAnalysis.UnusedFunctionParameter.Found, Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- WordPress hook stubs for standalone runner proof.
function add_filter( string $hook_name, callable $callback, int $priority = 10, int $accepted_args = 1 ): bool {
	RAN_WP_Branch_Updater_RunnerHooks::$filters[ $hook_name ] = $callback;
	return true;
}
// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound, Generic.CodeAnalysis.UnusedFunctionParameter.Found, Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- WordPress hook stubs for standalone runner proof.
function remove_filter( string $hook_name, callable $callback, int $priority = 10 ): bool {
	unset( RAN_WP_Branch_Updater_RunnerHooks::$filters[ $hook_name ] );
	return true;
}
// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound, Generic.CodeAnalysis.UnusedFunctionParameter.Found, Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- WordPress hook stubs for standalone runner proof.
function add_action( string $hook_name, callable $callback, int $priority = 10, int $accepted_args = 1 ): bool {
	RAN_WP_Branch_Updater_RunnerHooks::$actions[ $hook_name ] = $callback;
	return true;
}
// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound, Generic.CodeAnalysis.UnusedFunctionParameter.Found, Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- WordPress hook stubs for standalone runner proof.
function remove_action( string $hook_name, callable $callback, int $priority = 10 ): bool {
	unset( RAN_WP_Branch_Updater_RunnerHooks::$actions[ $hook_name ] );
	return true;
}
/** @param callable|string|array<int,mixed>|false $callback */
// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound, Generic.CodeAnalysis.UnusedFunctionParameter.Found, Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- WordPress hook stubs for standalone runner proof.
function has_action( string $hook_name, callable|string|array|false $callback = false ): int|false {
	return isset( RAN_WP_Branch_Updater_RunnerHooks::$actions[ $hook_name ] ) ? 10 : false;
}
// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Stub wp_get_theme() for pre-lock child-theme preflight unit proof.
function wp_get_theme( string $stylesheet = '' ): WP_Theme {
	return new WP_Theme( $stylesheet );
}

$workspace   = TestWorkspace::create( 'ran-branch-runner-faults' );
$custody     = $workspace->make_dir( 'custody' );
$plugins_dir = $workspace->make_dir( 'plugins' );
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- WordPress defines WP_PLUGIN_DIR.
define( 'WP_PLUGIN_DIR', $plugins_dir );

$plugin_zip        = $workspace->make_zip( array( 'repository/demo/demo.php' => "<?php\n/*\nPlugin Name: Demo\nVersion: 1.2.3\n*/\n" ), 'plugin.zip' );
$missing_child_zip = $workspace->make_zip( array( 'repository/demo/style.css' => "/*\nTheme Name: Child\nVersion: 1.2.3\nTemplate: missing-parent\n*/\n" ), 'child-missing.zip' );
$newer_php_zip     = $workspace->make_zip( array( 'repository/demo/demo.php' => "<?php\n/*\nPlugin Name: Demo\nVersion: 1.2.3\nRequires PHP: 99.4\n*/\n" ), 'newer-php.zip' );
$newer_wp_zip      = $workspace->make_zip( array( 'repository/demo/demo.php' => "<?php\n/*\nPlugin Name: Demo\nVersion: 1.2.3\nRequires at least: 99.1\n*/\n" ), 'newer-wp.zip' );

$acquire_zip = static fn( string $fixture, BranchTarget $t ): Closure => static fn (): PreparedArchive => PreparedArchive::download_and_validate(
	'abc123',
	static function ( string $dest, int $max ) use ( $fixture ): void {
		unset( $max );
		copy( $fixture, $dest );
	},
	$t,
	$custody
);

$executor = new WordPressCorePackageExecutor(
	static function ( string $action, string $type, string $archive_path, ?object $offer ): mixed {
		unset( $offer );
		++RAN_WP_Branch_Updater_RunnerHooks::$executes;
		$extra = array(
			'type'   => $type,
			'action' => $action,
		);
		if ( 'update' === $action ) {
			$extra[ $type ] = 'plugin' === $type ? 'demo/demo.php' : 'demo';
		}
		$pre = RAN_WP_Branch_Updater_RunnerHooks::$filters['upgrader_pre_download'] ?? null;
		if ( is_callable( $pre ) ) {
			$pre( false, $archive_path, null, $extra );
		}
		$complete = RAN_WP_Branch_Updater_RunnerHooks::$actions['upgrader_process_complete'] ?? null;
		if ( is_callable( $complete ) ) {
			$complete( new stdClass(), $extra );
		}
		return true;
	}
);
$runner   = new BranchDeploymentRunner( $executor, $workspace->path( '.maintenance' ), static fn ( BranchTarget $t ): string => $plugins_dir . '/' . $t->slug );

// 1. Pre-lock child-theme preflight proof (Bug #1 fix): missing parent theme fails BEFORE with_lock() and mark_mutation_started().
$child_target                                = new BranchTarget( 'theme', 'demo', 'install', 'demo' );
$child_host                                  = new ConfigurableBranchHost(
	$acquire_zip( $missing_child_zip, $child_target ),
	pre_lock: null,
	locked: null,
);
RAN_WP_Branch_Updater_RunnerHooks::$executes = 0;
$child_out                                   = $runner->run( $child_target, $child_host );
TestWorkspace::assert_that(
	Outcome::PREFLIGHT_FAILED === $child_out
		&& Outcome::PREFLIGHT_FAILED === $child_host->outcome
		&& FailureReason::CORE_INVALID_REQUEST === $child_host->reason
		&& 'theme_parent_missing' === $child_host->detail
		&& 0 === $child_host->lock_calls
		&& 0 === $child_host->fence_calls
		&& 0 === RAN_WP_Branch_Updater_RunnerHooks::executes()
		&& array() === glob( $custody . '/*' ),
	'missing child-theme parent must fail pre-lock before with_lock(), mark_mutation_started(), or Core execution, and clean up'
);

// 2. #2099 detail preservation proof: REQUIRES_NEWER_PHP and REQUIRES_NEWER_WP propagate screened version strings through BranchFailure and BranchHost::finish().
// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Standalone CLI fixture models WordPress $wp_version global.
$GLOBALS['wp_version'] = '6.8';
$plugin_target         = new BranchTarget( 'plugin', 'demo', 'update', 'demo', 'demo/demo.php' );
foreach ( array(
	array( $newer_php_zip, FailureReason::REQUIRES_NEWER_PHP, '99.4' ),
	array( $newer_wp_zip, FailureReason::REQUIRES_NEWER_WP, '99.1' ),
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
	$compat_out  = $runner->run( $plugin_target, $compat_host );
	TestWorkspace::assert_that(
		Outcome::ARCHIVE_INTEGRITY_FAILED === $compat_out
			&& $expected_reason === $compat_host->reason
			&& $expected_version_detail === $compat_host->detail
			&& 0 === $compat_host->lock_calls
			&& 0 === $compat_host->fence_calls,
		'#2099 detail preservation must propagate ' . $expected_reason->value . ':' . $expected_version_detail . ' to BranchHost::finish()'
	);
}

// 3. Pre-fence host_outcome pass-through (string preserved for host-owned outcomes, Outcome enum for runner-owned; post-fence throws settle as INTERRUPTED).
foreach ( array( 'already_managed', 'deployment_file_mods_disabled', 'policy_forced_off', 'branch_selection_changed' ) as $host_code ) {
	$h   = new ConfigurableBranchHost(
		$acquire_zip( $plugin_zip, $plugin_target ),
		policy_failure: BranchFailure::host_outcome( $host_code ),
	);
	$out = $runner->run( $plugin_target, $h );
	TestWorkspace::assert_that( $host_code === $out && $host_code === $h->outcome && 1 === $h->finish_calls && 0 === $h->lock_calls, 'pre-fence host outcome passes through as string: ' . $host_code );
}

$post_fence_host = new ConfigurableBranchHost(
	$acquire_zip( $plugin_zip, $plugin_target ),
	read_failures: array( 'installed' => BranchFailure::host_outcome( 'already_managed' ) ),
);
$post_fence_out  = $runner->run( $plugin_target, $post_fence_host );
TestWorkspace::assert_that( Outcome::INTERRUPTED === $post_fence_out && 1 === $post_fence_host->fence_calls, 'post-fence host_outcome throw still settles unconditionally as Outcome::INTERRUPTED' );

// 4. read_target('restored') non-ambiguous throw maps to RESTORATION_UNCERTAIN + BASELINE_UNREADABLE (while ambiguous throw escapes).
$refuse_runner       = new BranchDeploymentRunner(
	new WordPressCorePackageExecutor( static fn (): bool => false ),
	$workspace->path( '.maintenance' ),
	static fn ( BranchTarget $t ): string => $plugins_dir . '/' . $t->slug
);
$restored_throw_host = new ConfigurableBranchHost(
	$acquire_zip( $plugin_zip, $plugin_target ),
	read_failures: array( 'restored' => new RuntimeException( 'temporary facts read error' ) ),
);
$restored_throw_out  = $refuse_runner->run( $plugin_target, $restored_throw_host );
TestWorkspace::assert_that(
	Outcome::RESTORATION_UNCERTAIN === $restored_throw_out
		&& FailureReason::BASELINE_UNREADABLE === $restored_throw_host->reason,
	'non-ambiguous throw in read_target(restored) maps to RESTORATION_UNCERTAIN + BASELINE_UNREADABLE'
);

$restored_ambig_host = new ConfigurableBranchHost(
	$acquire_zip( $plugin_zip, $plugin_target ),
	read_failures: array( 'restored' => new RuntimeException( 'wrapped read failure', 0, BranchFailure::ambiguous( FailureReason::DURABILITY_UNCERTAIN ) ) ),
);
$caught_ambig        = TestWorkspace::assert_throws(
	static fn () => $refuse_runner->run( $plugin_target, $restored_ambig_host ),
	BranchFailure::class,
	'wrapped ambiguous throw in read_target(restored) escapes'
);
TestWorkspace::assert_that(
	$caught_ambig->ambiguous && FailureReason::DURABILITY_UNCERTAIN === $caught_ambig->reason && 0 === $restored_ambig_host->finish_calls,
	'wrapped ambiguous throw in read_target(restored) escapes without calling finish()'
);

// Reordered-key restored snapshot with identical values settles as UPGRADER_FAILED (field-wise comparison).
$reordered_restored_host = new ConfigurableBranchHost(
	$acquire_zip( $plugin_zip, $plugin_target ),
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
$reordered_out           = $refuse_runner->run( $plugin_target, $reordered_restored_host );
TestWorkspace::assert_that(
	Outcome::UPGRADER_FAILED === $reordered_out
		&& FailureReason::CORE_WORDPRESS_REFUSED === $reordered_restored_host->reason,
	'reordered-key restored snapshot with identical values settles as UPGRADER_FAILED, not RESTORATION_UNCERTAIN'
);

// Wrapped ambiguous failures (host_outcome or CLEANUP_ALSO_FAILED wrapping ambiguous) escape intact and preserve cleanup_failed.
foreach ( array(
	'host_outcome wrapping ambiguous'        => BranchFailure::host_outcome( 'provider_failed', FailureReason::ZIP_INVALID, null, BranchFailure::ambiguous( FailureReason::LOCK_STORAGE, 'wrapped db down' ) ),
	'CLEANUP_ALSO_FAILED wrapping ambiguous' => new BranchFailure( 'cleanup failed', FailureReason::CLEANUP_ALSO_FAILED, null, null, false, true, BranchFailure::ambiguous( FailureReason::LOCK_RELEASE, 'release lost' ) ),
) as $wrap_label => $wrapped_failure ) {
	$wrap_host       = new ConfigurableBranchHost(
		$acquire_zip( $plugin_zip, $plugin_target ),
		lock_failure: $wrapped_failure,
	);
	$caught_wrap     = TestWorkspace::assert_throws(
		static fn () => $runner->run( $plugin_target, $wrap_host ),
		BranchFailure::class,
		'wrapped ambiguous failure escapes: ' . $wrap_label
	);
	$expected_reason = 'host_outcome wrapping ambiguous' === $wrap_label ? FailureReason::LOCK_STORAGE : FailureReason::LOCK_RELEASE;
	TestWorkspace::assert_that(
		$caught_wrap->ambiguous
			&& $expected_reason === $caught_wrap->reason
			&& ( 'CLEANUP_ALSO_FAILED wrapping ambiguous' !== $wrap_label || $caught_wrap->cleanup_failed )
			&& 0 === $wrap_host->finish_calls,
		'wrapped ambiguous failure escapes without flattening: ' . $wrap_label
	);
}

$make_tamper_lock = static function ( ?Throwable $failure = null ) use ( $custody ): WordPressUpdaterLock {
	return new class( $custody, $failure ) extends WordPressUpdaterLock {
		public function __construct( private string $custody, private ?Throwable $failure ) {}
		public function run( callable $operation ): mixed {
			// phpcs:ignore Universal.Operators.DisallowShortTernary.Found -- Empty glob fallback before tampering staged archive.
			foreach ( glob( $this->custody . '/*' ) ?: array() as $staged ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Tamper staged archive so cleanup fails before finish() or alongside ambiguous lock failure.
				file_put_contents( $staged, 'tampered' );
			}
			if ( null !== $this->failure ) {
				throw $this->failure;
			}
			return $operation();
		}
	};
};

// Wrapped ambiguous failure thrown by finish() preserves cleanup_failed=true when staged cleanup failed.
$finish_ambig_host = new ConfigurableBranchHost(
	$acquire_zip( $plugin_zip, $plugin_target ),
	lock: $make_tamper_lock(),
	finish_failure: new RuntimeException( 'db wrapper', 0, BranchFailure::ambiguous( FailureReason::DURABILITY_UNCERTAIN, 'finish lost' ) ),
);
$caught_finish     = TestWorkspace::assert_throws(
	static fn () => $runner->run( $plugin_target, $finish_ambig_host ),
	BranchFailure::class,
	'wrapped ambiguous failure thrown by finish() escapes'
);
TestWorkspace::assert_that(
	$caught_finish->ambiguous
		&& FailureReason::DURABILITY_UNCERTAIN === $caught_finish->reason
		&& $caught_finish->cleanup_failed,
	'wrapped ambiguous failure thrown by finish() unwraps and preserves cleanup_failed=true'
);
TestWorkspace::remove_tree( $custody );
$workspace->make_dir( 'custody' );

// 5. Ambiguous failure escapes AND preserves cleanup_failed=true via with_cleanup_failed() when staged file was tampered/cannot clean.
$tamper_ambig_host = new ConfigurableBranchHost(
	$acquire_zip( $plugin_zip, $plugin_target ),
	lock: $make_tamper_lock( BranchFailure::ambiguous( FailureReason::LOCK_STORAGE, 'db down' ) ),
);
$escaped_ambig     = TestWorkspace::assert_throws(
	static fn () => $runner->run( $plugin_target, $tamper_ambig_host ),
	BranchFailure::class,
	'ambiguous lock failure escapes'
);
TestWorkspace::assert_that(
	$escaped_ambig->ambiguous
		&& FailureReason::LOCK_STORAGE === $escaped_ambig->reason
		&& $escaped_ambig->cleanup_failed
		&& 0 === $tamper_ambig_host->finish_calls,
	'ambiguous lock failure preserves cleanup_failed=true via with_cleanup_failed() without calling finish()'
);
TestWorkspace::remove_tree( $custody );
$workspace->make_dir( 'custody' );

// 6. Pre-lock head verification runs before lock and cleans up without locking on failure.
$head_fail_host = new ConfigurableBranchHost(
	$acquire_zip( $plugin_zip, $plugin_target ),
	head_failure: BranchFailure::host_outcome( 'stale_event' ),
);
$head_fail_out  = $runner->run( $plugin_target, $head_fail_host );
TestWorkspace::assert_that( 'stale_event' === $head_fail_out && 1 === $head_fail_host->verify_calls && 0 === $head_fail_host->lock_calls && array() === glob( $custody . '/*' ), 'pre-lock head failure cleans up without acquiring lock' );

// 7. Generic lock contention maps to Outcome::LOCK_UNAVAILABLE and records terminal outcome.
$lock_fail_host = new ConfigurableBranchHost(
	$acquire_zip( $plugin_zip, $plugin_target ),
	lock_failure: new BranchFailure( 'held', FailureReason::LOCK_HELD ),
);
$lock_fail_out  = $runner->run( $plugin_target, $lock_fail_host );
TestWorkspace::assert_that( Outcome::LOCK_UNAVAILABLE === $lock_fail_out && FailureReason::LOCK_HELD === $lock_fail_host->reason && 1 === $lock_fail_host->finish_calls, 'lock contention settles as Outcome::LOCK_UNAVAILABLE with LOCK_HELD' );

// 8. Empty download classifies as ARCHIVE_DOWNLOAD_FAILED + ZIP_INVALID with clean temp removal, while identity tamper remains ARCHIVE_INTEGRITY_FAILED + ARCHIVE_CUSTODY_CHANGED.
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
$empty_download_out  = $runner->run( $plugin_target, $empty_download_host );
TestWorkspace::assert_that(
	Outcome::ARCHIVE_DOWNLOAD_FAILED === $empty_download_out
		&& Outcome::ARCHIVE_DOWNLOAD_FAILED === $empty_download_host->outcome
		&& FailureReason::ZIP_INVALID === $empty_download_host->reason
		&& null === $empty_download_host->detail
		&& ! $empty_download_host->cleanup_failed
		&& 0 === $empty_download_host->lock_calls
		&& 0 === $empty_download_host->fence_calls
		&& array() === glob( $custody . '/*' ),
	'empty download returns ARCHIVE_DOWNLOAD_FAILED + ZIP_INVALID and cleans up temp file cleanly'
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
$tamper_download_out    = $runner->run( $plugin_target, $tamper_download_host );
$tamper_download_kept   = '' !== $tampered_download_path && is_file( $tampered_download_path );
TestWorkspace::assert_that(
	Outcome::ARCHIVE_INTEGRITY_FAILED === $tamper_download_out
		&& Outcome::ARCHIVE_INTEGRITY_FAILED === $tamper_download_host->outcome
		&& FailureReason::ARCHIVE_CUSTODY_CHANGED === $tamper_download_host->reason
		&& 'identity' === $tamper_download_host->detail
		&& $tamper_download_host->cleanup_failed
		&& $tamper_download_kept
		&& 0 === $tamper_download_host->lock_calls
		&& 0 === $tamper_download_host->fence_calls,
	'identity tamper during download remains ARCHIVE_INTEGRITY_FAILED + ARCHIVE_CUSTODY_CHANGED with cleanup_failed=true'
);

// 9. Reason-less host_outcome survives CLEANUP_ALSO_FAILED wrapper during $acquire, outer-over-inner precedence holds, and wrapped ambiguous still escapes.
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
$wrapped_host_out  = $runner->run( $plugin_target, $wrapped_host );
$wrapped_host_kept = '' !== $wrapped_host_path && is_file( $wrapped_host_path );
TestWorkspace::assert_that(
	'provider_rate_limited' === $wrapped_host_out
		&& 'provider_rate_limited' === $wrapped_host->outcome
		&& FailureReason::CLEANUP_ALSO_FAILED === $wrapped_host->reason
		&& null === $wrapped_host->detail
		&& $wrapped_host->cleanup_failed
		&& $wrapped_host_kept
		&& 1 === $wrapped_host->finish_calls
		&& 0 === $wrapped_host->lock_calls,
	'reason-less host_outcome thrown in $acquire survives CLEANUP_ALSO_FAILED wrapper and preserves cleanup_failed=true'
);

$outer_inner_host = new ConfigurableBranchHost(
	$acquire_zip( $plugin_zip, $plugin_target ),
	policy_failure: BranchFailure::host_outcome(
		'outer_code',
		null,
		null,
		BranchFailure::host_outcome( 'inner_code', FailureReason::ZIP_INVALID )
	),
);
$outer_inner_out  = $runner->run( $plugin_target, $outer_inner_host );
TestWorkspace::assert_that(
	'outer_code' === $outer_inner_out
		&& 'outer_code' === $outer_inner_host->outcome
		&& FailureReason::ZIP_INVALID === $outer_inner_host->reason
		&& 1 === $outer_inner_host->finish_calls,
	'outer non-ambiguous host_outcome preserves outer-over-inner outcome precedence and wrapped inner reason'
);

foreach ( array(
	'cleanup -> host_outcome -> inner' => new BranchFailure(
		'cleanup failed',
		FailureReason::CLEANUP_ALSO_FAILED,
		null,
		null,
		false,
		true,
		BranchFailure::host_outcome(
			'outer_code',
			null,
			null,
			new BranchFailure( 'bad header', FailureReason::HEADER_UNREADABLE, null, 'Plugin Name' )
		)
	),
	'host_outcome -> cleanup -> inner' => BranchFailure::host_outcome(
		'outer_code',
		null,
		null,
		new BranchFailure(
			'cleanup failed',
			FailureReason::CLEANUP_ALSO_FAILED,
			null,
			null,
			false,
			true,
			new BranchFailure( 'bad header', FailureReason::HEADER_UNREADABLE, null, 'Plugin Name' )
		)
	),
) as $chain_label => $chained_failure ) {
	$chain_host = new ConfigurableBranchHost(
		$acquire_zip( $plugin_zip, $plugin_target ),
		acquire_failure: $chained_failure,
	);
	$chain_out  = $runner->run( $plugin_target, $chain_host );
	TestWorkspace::assert_that(
		'outer_code' === $chain_out
			&& 'outer_code' === $chain_host->outcome
			&& FailureReason::HEADER_UNREADABLE === $chain_host->reason
			&& 'Plugin Name' === $chain_host->detail
			&& $chain_host->cleanup_failed
			&& 1 === $chain_host->finish_calls,
		'reason-less host_outcome preserves outer outcome, inner reason/detail, and cleanup_failed: ' . $chain_label
	);
}

$detail_only_host = new ConfigurableBranchHost(
	$acquire_zip( $plugin_zip, $plugin_target ),
	policy_failure: BranchFailure::host_outcome(
		'outer_code',
		null,
		'http_429',
		BranchFailure::host_outcome( 'inner_code' )
	),
);
$detail_only_out  = $runner->run( $plugin_target, $detail_only_host );
TestWorkspace::assert_that(
	'outer_code' === $detail_only_out
		&& 'outer_code' === $detail_only_host->outcome
		&& null === $detail_only_host->reason
		&& 'http_429' === $detail_only_host->detail
		&& 1 === $detail_only_host->finish_calls,
	'reason-less host_outcome without an inner reason preserves its own detail'
);

$reasonless_ambig_host = new ConfigurableBranchHost(
	$acquire_zip( $plugin_zip, $plugin_target ),
	lock_failure: BranchFailure::host_outcome(
		'outer_code',
		null,
		null,
		BranchFailure::ambiguous( FailureReason::LOCK_STORAGE, 'wrapped db down' )
	),
);
$caught_reasonless_amb = TestWorkspace::assert_throws(
	static fn () => $runner->run( $plugin_target, $reasonless_ambig_host ),
	BranchFailure::class,
	'reason-less outer host_outcome wrapping ambiguous escapes'
);
TestWorkspace::assert_that(
	$caught_reasonless_amb->ambiguous
		&& FailureReason::LOCK_STORAGE === $caught_reasonless_amb->reason
		&& 0 === $reasonless_ambig_host->finish_calls,
	'reason-less outer host_outcome wrapping ambiguous failure still escapes unflattened'
);

echo "PASS 1.0 runner fault-injection, pre-lock child-theme preflight, #2099 detail, and ambiguous cleanup proofs\n";
