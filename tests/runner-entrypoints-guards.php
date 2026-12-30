<?php
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Standalone process-local variables never enter WordPress runtime; declarations remain checked.
/**
 * Standalone proofs for deploy_plugin()/deploy_theme() install guards, VCS protection, and default staging cleanup.
 *
 * Exercises pre-lock/locked TOCTOU refusals, resolved_ref validation, parent VCS opt-in,
 * direct-filesystem checks, and abrupt-termination staging-directory shutdown cleanup.
 */

declare(strict_types=1);

require dirname( __DIR__ ) . '/vendor/autoload.php';
require_once __DIR__ . '/Support/wordpress-function-stubs.php';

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

$workspace = TestWorkspace::create( 'ran-branch-entrypoints-guards' );
$root      = $workspace->root();
foreach ( array( 'tmp', 'explicit', 'plugins', 'themes' ) as $dir ) {
	$workspace->make_dir( $dir );
}
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- WordPress defines WP_PLUGIN_DIR.
define( 'WP_PLUGIN_DIR', $root . '/plugins' );
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- WordPress defines WP_CONTENT_DIR.
define( 'WP_CONTENT_DIR', $root );

$copy_zip = static function ( string $source, ?string &$seen_dest = null, ?Closure $extra = null ): Closure {
	return static function ( string $dest, int $max ) use ( $source, &$seen_dest, $extra ): void {
		unset( $max );
		$seen_dest = $dest;
		copy( $source, $dest );
		if ( null !== $extra ) {
			$extra( $dest );
		}
	};
};

$guard_state = new class() {
	public int $executes      = 0;
	public string $probe_dir  = '';
	public string $probe_file = '';
};
$reset_state = static function () use ( $root, $guard_state ): void {
	WordPressStubState::reset( $root . '/themes', $root . '/tmp' );
	$guard_state->executes = 0;
};

$plugin_zip = $workspace->make_zip( array( 'repository/demo/demo.php' => "<?php\n/*\nPlugin Name: Demo\nVersion: 1.0.0\n*/\n" ), 'plugin.zip' );
$runner     = new BranchDeploymentRunner(
	new WordPressCorePackageExecutor(
		static function ( string $action, string $type, string $archive_path, ?object $offer ) use ( $guard_state ): mixed {
			unset( $offer );
			++$guard_state->executes;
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
	$root . '/.maintenance'
);

$cli_args = is_array( $argv ?? null ) ? $argv : array();
if ( isset( $cli_args[1] ) && '--fatal-owned-staging-probe' === $cli_args[1] && is_string( $cli_args[2] ?? null ) ) {
	$report_path = $cli_args[2];
	$reset_state();
	$guard_state->probe_dir  = '';
	$guard_state->probe_file = '';
	register_shutdown_function(
		static function () use ( $report_path, $guard_state ): void {
			WordPressStubState::do_action( 'shutdown' );
			$owned_dir = $guard_state->probe_dir;
			$seen_file = $guard_state->probe_file;
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Persist child owned-staging cleanup proof for parent assertion.
			file_put_contents(
				$report_path,
				implode(
					',',
					array(
						'' !== $owned_dir ? 1 : 0,
						'' !== $seen_file && is_file( $seen_file ) ? 1 : 0,
						'' !== $owned_dir && is_dir( $owned_dir ) ? 1 : 0,
					)
				)
			);
		}
	);
	$fatal_runner = new BranchDeploymentRunner(
		new WordPressCorePackageExecutor(
			static function ( string $action, string $type, string $archive_path ) use ( $guard_state ): mixed {
				unset( $action, $type );
				$guard_state->probe_file = $archive_path;
				$guard_state->probe_dir  = dirname( $archive_path );
				exit( 1 );
			}
		),
		$root . '/.maintenance'
	);
	$fatal_runner->deploy_plugin( 'demo', 'ref-fatal-dir', $copy_zip( $plugin_zip ), new BranchDeploymentOptions( operation: 'install', subdirectory: 'demo', lock: new RecordingUpdaterLock() ) );
	exit( 0 );
}

// 1. Install pre-lock refusal over non-package folder, working copy (.git), dangling/live symlink, case collision, and already-installed package.
foreach ( array(
	array( 'plugin', 'demo', 'folder', $root . '/plugins/demo', null ),
	array( 'plugin', 'demo', 'vcs', $root . '/plugins/demo', FailureReason::TARGET_IS_WORKING_COPY ),
	array( 'plugin', 'demo', 'dangling', $root . '/plugins/demo', FailureReason::TARGET_IS_SYMLINK ),
	array( 'plugin', 'demo', 'symlink_dir', $root . '/plugins/demo', FailureReason::TARGET_IS_SYMLINK ),
	array( 'plugin', 'demo', 'case_alias', $root . '/plugins/Demo', null ),
	array( 'plugin', 'demo', 'installed', $root . '/plugins/demo', null ),
	array( 'theme', 'alt', 'folder', $root . '/themes/alt', null ),
	array( 'theme', 'alt', 'vcs', $root . '/themes/alt', FailureReason::TARGET_IS_WORKING_COPY ),
	array( 'theme', 'alt', 'symlink_dir', $root . '/themes/alt', FailureReason::TARGET_IS_SYMLINK ),
	array( 'theme', 'alt', 'installed', $root . '/themes/alt', null ),
) as [$pkg_type, $slug, $case, $target_path, $expected_reason] ) {
	$reset_state();
	if ( in_array( $case, array( 'folder', 'case_alias', 'vcs' ), true ) ) {
		$workspace->make_dir( substr( $target_path, strlen( $root ) + 1 ) );
		if ( 'vcs' === $case ) {
			$workspace->write_file( substr( $target_path, strlen( $root ) + 1 ) . '/.git', 'gitdir: /tmp/fake' );
		}
	} elseif ( 'dangling' === $case ) {
		symlink( $root . '/missing-target', $target_path );
	} elseif ( 'symlink_dir' === $case ) {
		$workspace->make_dir( 'symlink-real-' . $slug );
		symlink( $root . '/symlink-real-' . $slug, $target_path );
	} elseif ( 'plugin' === $pkg_type ) {
		WordPressStubState::$disk_plugins['demo/demo.php'] = array( 'Version' => '1.0.0' );
	} else {
		WordPressStubState::$disk_themes['alt'] = '1.0.0';
	}
	$dl   = false;
	$lock = new RecordingUpdaterLock();
	$cb   = static function () use ( &$dl ): void {
		$dl = true;
	};
	$opts = new BranchDeploymentOptions( operation: 'install', subdirectory: $slug, lock: $lock );
	$res  = 'plugin' === $pkg_type ? $runner->deploy_plugin( $slug, 'ref-1', $cb, $opts ) : $runner->deploy_theme( $slug, 'ref-1', $cb, $opts );
	TestWorkspace::assert_that( Outcome::POLICY_BLOCKED === $res['outcome'] && $expected_reason === $res['reason'] && ! $res['cleanup_failed'] && ! $dl && 0 === $lock->calls && 0 === $guard_state->executes && array() === glob( $root . '/tmp/ran-branch-updater-*' ), $pkg_type . ' install pre-lock refused (' . $case . ')' );
	if ( in_array( $case, array( 'folder', 'case_alias', 'vcs' ), true ) ) {
		TestWorkspace::remove_tree( $target_path );
	} elseif ( 'dangling' === $case ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Clean dangling symlink.
		unlink( $target_path );
	} elseif ( 'symlink_dir' === $case ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Clean live target symlink.
		unlink( $target_path );
		TestWorkspace::remove_tree( $root . '/symlink-real-' . $slug );
	}
}

// Locked TOCTOU refusal when target folder, VCS checkout, or installed record appears between pre_lock and locked.
foreach ( array(
	'disk'     => null,
	'vcs'      => FailureReason::TARGET_IS_WORKING_COPY,
	'registry' => null,
) as $toctou => $expected_reason ) {
	$reset_state();
	$seen = null;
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
	$res  = $runner->deploy_plugin( 'demo', 'ref-1', $copy_zip( $plugin_zip, $seen ), new BranchDeploymentOptions( operation: 'install', subdirectory: 'demo', lock: $lock ) );
	TestWorkspace::assert_that( Outcome::POLICY_BLOCKED === $res['outcome'] && $expected_reason === $res['reason'] && ! $res['cleanup_failed'] && 1 === $lock->calls && 0 === $guard_state->executes && is_string( $seen ) && ! is_dir( dirname( $seen ) ), 'locked TOCTOU install refused (' . $toctou . ')' );
	if ( 'disk' === $toctou || 'vcs' === $toctou ) {
		TestWorkspace::remove_tree( $root . '/plugins/demo' );
	}
}

// 2. Reject empty, whitespace, and control-character $resolved_ref in PreparedArchive and deploy_plugin()/deploy_theme() before download/lock.
$target_for_ref = new BranchTarget( 'plugin', 'demo', 'install', 'demo' );
$noop           = static function (): void {};
foreach ( array( '', '   ', "\t", "main\n", "main\0", "ref\x7F" ) as $bad_ref ) {
	TestWorkspace::assert_throws( static fn () => PreparedArchive::download_and_validate( $bad_ref, $noop, $target_for_ref, $root . '/explicit' ), InvalidArgumentException::class, 'expected InvalidArgumentException: PreparedArchive ref' );
	TestWorkspace::assert_throws( static fn () => $runner->deploy_plugin( 'demo', $bad_ref, $noop, new BranchDeploymentOptions( operation: 'install' ) ), InvalidArgumentException::class, 'expected InvalidArgumentException: deploy_plugin() ref' );
	TestWorkspace::assert_throws( static fn () => $runner->deploy_theme( 'alt', $bad_ref, $noop, new BranchDeploymentOptions( operation: 'install' ) ), InvalidArgumentException::class, 'expected InvalidArgumentException: deploy_theme() ref' );
}
TestWorkspace::assert_that( array() === glob( $root . '/tmp/ran-branch-updater-*' ), 'invalid resolved_ref creates no default staging dir' );

// 3. Per-run random default staging dir: unique per run, removed on success & ambiguous throw, cleanup_failed propagation, explicit dir preserved.
$reset_state();
$seen_a = null;
$seen_b = null;
$res_a  = $runner->deploy_plugin( 'demo', 'ref-a', $copy_zip( $plugin_zip, $seen_a ), new BranchDeploymentOptions( operation: 'install', subdirectory: 'demo', lock: new RecordingUpdaterLock() ) );
$reset_state();
$res_b = $runner->deploy_plugin( 'demo', 'ref-b', $copy_zip( $plugin_zip, $seen_b ), new BranchDeploymentOptions( operation: 'install', subdirectory: 'demo', lock: new RecordingUpdaterLock() ) );
TestWorkspace::assert_that( Outcome::DEPLOYED === $res_a['outcome'] && Outcome::DEPLOYED === $res_b['outcome'] && is_string( $seen_a ) && is_string( $seen_b ) && dirname( $seen_a ) !== dirname( $seen_b ) && ! is_dir( dirname( $seen_a ) ) && ! is_dir( dirname( $seen_b ) ), 'default staging dir is unique per run and removed on normal completion' );

foreach ( array( false, true ) as $with_stray ) {
	$reset_state();
	$seen_ambig    = null;
	$extra         = $with_stray ? static function ( string $dest ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Drop stray file to force rmdir failure on ambiguous throw.
		file_put_contents( dirname( $dest ) . '/stray.tmp', 'keep' );
	} : null;
	$acquire_ambig = $copy_zip( $plugin_zip, $seen_ambig, $extra );
	$caught_ambig  = TestWorkspace::assert_throws(
		static fn () => $runner->deploy_plugin( 'demo', 'ref-ambig', $acquire_ambig, new BranchDeploymentOptions( operation: 'install', subdirectory: 'demo', lock: new RecordingUpdaterLock( BranchFailure::ambiguous( FailureReason::LOCK_STORAGE ) ) ) ),
		BranchFailure::class,
		'ambiguous BranchFailure escapes'
	);
	TestWorkspace::assert_that( $caught_ambig->ambiguous && FailureReason::LOCK_STORAGE === $caught_ambig->reason && $caught_ambig->cleanup_failed === $with_stray && is_string( $seen_ambig ) && is_dir( dirname( $seen_ambig ) ) === $with_stray, 'ambiguous BranchFailure default staging cleanup (stray=' . ( $with_stray ? 'yes' : 'no' ) . ')' );
	if ( $with_stray ) {
		TestWorkspace::remove_tree( dirname( $seen_ambig ) );
	}
}

foreach ( array(
	array( 'deployed', true, Outcome::DEPLOYED, FailureReason::CLEANUP_ALSO_FAILED ),
	array( 'zip_invalid', false, Outcome::ARCHIVE_DOWNLOAD_FAILED, FailureReason::ZIP_INVALID ),
) as [$label, $write_zip, $expected_out, $expected_reason] ) {
	$reset_state();
	$seen_stray = null;
	$drop_stray = static function ( string $dest ) use ( &$seen_stray ): void {
		$seen_stray = $dest;
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Drop stray file to force rmdir failure.
		file_put_contents( dirname( $dest ) . '/stray.tmp', 'keep' );
	};
	$res_stray  = $runner->deploy_plugin( 'demo', 'ref-stray', $write_zip ? $copy_zip( $plugin_zip, $seen_stray, $drop_stray ) : $drop_stray, new BranchDeploymentOptions( operation: 'install', subdirectory: 'demo', lock: new RecordingUpdaterLock() ) );
	TestWorkspace::assert_that( $expected_out === $res_stray['outcome'] && $res_stray['cleanup_failed'] && $expected_reason === $res_stray['reason'] && is_string( $seen_stray ) && is_dir( dirname( $seen_stray ) ), 'non-empty default staging dir sets cleanup_failed=true (' . $label . ')' );
	TestWorkspace::remove_tree( dirname( $seen_stray ) );
}

$reset_state();
$res_exp = $runner->deploy_plugin( 'demo', 'ref-exp', $copy_zip( $plugin_zip ), new BranchDeploymentOptions( operation: 'install', staging_directory: $root . '/explicit', subdirectory: 'demo', lock: new RecordingUpdaterLock() ) );
TestWorkspace::assert_that( Outcome::DEPLOYED === $res_exp['outcome'] && ! $res_exp['cleanup_failed'] && is_dir( $root . '/explicit' ), 'explicit caller-supplied staging directory is preserved untouched' );

// 4. Parent-directory VCS checkout guard (O-B2): refused by default, allowed with opt-in, while direct target .git remains unconditional.
$parent_git = $workspace->write_file( 'plugins/.git', 'gitdir: /tmp/parent' );
try {
	$reset_state();
	$res_parent_refused = $runner->deploy_plugin( 'demo', 'ref-parent', $copy_zip( $plugin_zip ), new BranchDeploymentOptions( operation: 'install', subdirectory: 'demo', lock: new RecordingUpdaterLock() ) );
	TestWorkspace::assert_that( Outcome::POLICY_BLOCKED === $res_parent_refused['outcome'] && FailureReason::PARENT_VCS_CHECKOUT === $res_parent_refused['reason'] && 0 === $guard_state->executes, 'parent-directory VCS checkout is refused by default with PARENT_VCS_CHECKOUT' );

	$reset_state();
	$res_parent_allowed = $runner->deploy_plugin( 'demo', 'ref-parent-optin', $copy_zip( $plugin_zip ), new BranchDeploymentOptions( operation: 'install', subdirectory: 'demo', allow_parent_vcs_checkout: true, lock: new RecordingUpdaterLock() ) );
	TestWorkspace::assert_that( Outcome::DEPLOYED === $res_parent_allowed['outcome'] && 1 === $guard_state->executes, 'parent-directory VCS checkout proceeds when allow_parent_vcs_checkout is true' );

	// Direct target .git stays unconditionally refused even when allow_parent_vcs_checkout is true.
	$reset_state();
	$workspace->write_file( 'plugins/demo/.git', 'gitdir: /tmp/direct' );
	$res_direct = $runner->deploy_plugin( 'demo', 'ref-direct', $copy_zip( $plugin_zip ), new BranchDeploymentOptions( operation: 'install', subdirectory: 'demo', allow_parent_vcs_checkout: true, lock: new RecordingUpdaterLock() ) );
	TestWorkspace::assert_that( Outcome::POLICY_BLOCKED === $res_direct['outcome'] && FailureReason::TARGET_IS_WORKING_COPY === $res_direct['reason'] && 0 === $guard_state->executes, 'direct target .git stays unconditionally refused with TARGET_IS_WORKING_COPY even with allow_parent_vcs_checkout' );
	TestWorkspace::remove_tree( $root . '/plugins/demo' );
} finally {
	// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Clean parent .git marker.
	unlink( $parent_git );
}

// 5. Non-direct filesystem fails closed pre-lock with PREFLIGHT_FAILED/FILESYSTEM_UNSUPPORTED before downloading or locking.
$reset_state();
$fs_dl   = false;
$fs_lock = new RecordingUpdaterLock();
// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Standalone CLI fixture models non-direct WordPress $wp_filesystem global.
$GLOBALS['wp_filesystem'] = new stdClass();
try {
	$fs_res = $runner->deploy_plugin(
		'demo',
		'ref-fs',
		static function () use ( &$fs_dl ): void {
			$fs_dl = true;
		},
		new BranchDeploymentOptions( operation: 'install', subdirectory: 'demo', lock: $fs_lock )
	);
	TestWorkspace::assert_that(
		Outcome::PREFLIGHT_FAILED === $fs_res['outcome']
			&& FailureReason::FILESYSTEM_UNSUPPORTED === $fs_res['reason']
			&& ! $fs_dl
			&& 0 === $fs_lock->calls
			&& 0 === $guard_state->executes,
		'non-direct filesystem refuses deploy_plugin() pre-lock with PREFLIGHT_FAILED/FILESYSTEM_UNSUPPORTED'
	);
} finally {
	// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore standalone fixture $wp_filesystem global.
	$GLOBALS['wp_filesystem'] = null;
}

// 6. Abrupt termination during deploy_plugin() runs BranchDeploymentRunner's shutdown:PHP_INT_MAX-1 owned staging-dir cleanup after PreparedArchive's shutdown:PHP_INT_MAX-2 archive unlink.
$owned_report = $workspace->path( 'owned-staging-report.txt' );
$owned_result = TestWorkspace::run_php_child( array( __FILE__, '--fatal-owned-staging-probe', $owned_report ) );
// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read local report written by child shutdown handler.
$owned_raw = is_file( $owned_report ) ? file_get_contents( $owned_report ) : false;
TestWorkspace::assert_that( 0 !== $owned_result['exit_code'] && '1,0,0' === trim( (string) $owned_raw ), 'abrupt termination during deploy_plugin() removes both staged archive and default owned staging directory on shutdown' );

// 7. StandaloneWordPressHost::assert_mutation_allowed() passes require_wordpress: true to is_direct_filesystem_available(), failing closed when get_filesystem_method() is absent.
$fs_probe = $workspace->write_file(
	'fs-absent-probe.php',
	'<?php require $argv[1];'
	. '$target = new \RAN\WPBranchUpdater\V1\Runtime\BranchTarget( "plugin", "demo", "install" );'
	. '$host = new \RAN\WPBranchUpdater\V1\Runtime\StandaloneWordPressHost( $target, static fn (): never => throw new \RuntimeException( "unused" ), new \RAN\WPBranchUpdater\V1\WordPress\WordPressUpdaterLock() );'
	. 'try { $host->assert_mutation_allowed(); echo "ALLOW"; } catch ( \RAN\WPBranchUpdater\V1\Runtime\BranchFailure $e ) { echo ( $e->outcome?->value ?? "" ) . ":" . ( $e->reason?->value ?? "" ); }'
);
$fs_child = TestWorkspace::run_php_child( array( $fs_probe, dirname( __DIR__ ) . '/vendor/autoload.php' ) );
TestWorkspace::assert_that( 0 === $fs_child['exit_code'] && 'preflight_failed:filesystem_unsupported' === $fs_child['stdout'], 'StandaloneWordPressHost refuses missing get_filesystem_method() with PREFLIGHT_FAILED/FILESYSTEM_UNSUPPORTED' );

echo "PASS 1.0 runner install-guard, working-copy preservation, resolved_ref, and per-run default staging dir proofs\n";
