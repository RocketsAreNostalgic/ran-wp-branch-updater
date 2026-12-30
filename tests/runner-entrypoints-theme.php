<?php
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Standalone process-local variables never enter WordPress runtime; declarations remain checked.
/**
 * Standalone proofs for BranchDeploymentRunner::deploy_theme().
 *
 * Covers stylesheet containment, theme-cache refresh, missing-target refusal, Multisite
 * allowedthemes continuity, custom-host defense-in-depth, and file-mod policy.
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
use RAN\WPBranchUpdater\V1\Tests\Support\ConfigurableBranchHost;
use RAN\WPBranchUpdater\V1\Tests\Support\RecordingUpdaterLock;
use RAN\WPBranchUpdater\V1\Tests\Support\TestWorkspace;
use RAN\WPBranchUpdater\V1\Tests\Support\WordPressStubState;
use RAN\WPBranchUpdater\V1\WordPress\WordPressCorePackageExecutor;
use RAN\WPBranchUpdater\V1\WordPress\WordPressUpdaterLock;

$workspace = TestWorkspace::create( 'ran-branch-entrypoints-theme' );
$root      = $workspace->root();
foreach ( array( 'tmp', 'themes/demo', 'themes-demo', 'outside' ) as $dir ) {
	$workspace->make_dir( $dir );
}
$workspace->write_file( 'outside/style.css', "/* Theme Name: Outside */\n" );
symlink( $root . '/outside', $root . '/themes/linked' );
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- WordPress defines WP_CONTENT_DIR for theme-root fallback.
define( 'WP_CONTENT_DIR', $root );

$copy_zip = static function ( string $source, ?string &$seen_dest = null ): Closure {
	return static function ( string $dest, int $max ) use ( $source, &$seen_dest ): void {
		unset( $max );
		$seen_dest = $dest;
		copy( $source, $dest );
	};
};

$sim         = new class() {
	public bool $fail_exec      = false;
	public ?bool $set_net_allow = null;
	public int $executes        = 0;
	public string $next_version = '1.0.0';
};
$reset_state = static function ( string $theme_root, string $temp_dir ) use ( $sim ): void {
	WordPressStubState::reset( $theme_root, $temp_dir );
	$sim->fail_exec     = false;
	$sim->set_net_allow = null;
	$sim->executes      = 0;
	$sim->next_version  = '1.0.0';
};

$zip_v1 = $workspace->make_zip( array( 'repository/demo/style.css' => "/*\nTheme Name: Demo\nVersion: 1.0.0\n*/\n" ), 't1.zip' );
$zip_v2 = $workspace->make_zip( array( 'repository/demo/style.css' => "/*\nTheme Name: Demo\nVersion: 2.0.0\n*/\n" ), 't2.zip' );
$runner = new BranchDeploymentRunner(
	new WordPressCorePackageExecutor(
		static function ( string $action, string $type, string $archive_path, ?object $offer ) use ( $sim ): mixed {
			unset( $offer );
			++$sim->executes;
			$extra = array(
				'type'   => $type,
				'action' => $action,
			);
			if ( 'update' === $action ) {
				$extra['theme'] = 'demo';
			}
			WordPressStubState::apply_filters( 'upgrader_pre_download', false, $archive_path, null, $extra );
			if ( null !== $sim->set_net_allow ) {
				WP_Theme::$network_allowed['demo'] = $sim->set_net_allow;
			}
			if ( $sim->fail_exec ) {
				return new WP_Error( 'copy_failed', 'simulated upgrader failure' );
			}
			WordPressStubState::$disk_themes['demo'] = $sim->next_version;
			WordPressStubState::do_action( 'upgrader_process_complete', new stdClass(), $extra );
			return true;
		}
	),
	$root . '/.maintenance',
	static fn ( BranchTarget $target ): string => $root . '/themes/' . $target->slug
);

// 1. 3-arg deploy_theme() update with default staging dir + active parent template + style.css path inside theme root.
$seen = null;
$reset_state( $root . '/themes', $root . '/tmp/' );
WordPressStubState::$disk_themes['demo'] = '1.0.0';
WordPressStubState::$template            = 'demo';
$sim->next_version                       = '2.0.0';
$lock                                    = new RecordingUpdaterLock();
$res                                     = $runner->deploy_theme( 'demo', 'ref-2', $copy_zip( $zip_v2, $seen ), new BranchDeploymentOptions( subdirectory: 'demo', lock: $lock ) );
TestWorkspace::assert_that(
	Outcome::DEPLOYED === $res['outcome'] && null === $res['reason'] && ! $res['cleanup_failed']
		&& '2.0.0' === WordPressStubState::theme_version( 'demo' ) && 1 === $lock->calls
		&& is_string( $seen ) && 1 === preg_match( '/\A' . preg_quote( realpath( $root . '/tmp' ) . DIRECTORY_SEPARATOR . 'ran-branch-updater-', '/' ) . '[0-9a-f]{32}' . preg_quote( DIRECTORY_SEPARATOR, '/' ) . '/', $seen ) && ! is_dir( dirname( $seen ) ),
	'3-arg deploy_theme() update uses default staging dir, preserves parent active state, and deploys v2.0.0'
);

$style_css = $workspace->write_file( 'themes/demo/style.css', "/* Theme Name: Demo */\n" );
$res       = $runner->deploy_theme( $style_css, 'ref-style', $copy_zip( $zip_v2 ), new BranchDeploymentOptions( subdirectory: 'demo', lock: new RecordingUpdaterLock() ) );
TestWorkspace::assert_that( Outcome::DEPLOYED === $res['outcome'], 'absolute style.css strictly inside theme root normalizes to slug' );

WordPressStubState::$theme_root = '';
$res                            = $runner->deploy_theme( $style_css, 'ref-fallback', $copy_zip( $zip_v2 ), new BranchDeploymentOptions( subdirectory: 'demo', lock: new RecordingUpdaterLock() ) );
TestWorkspace::assert_that( Outcome::DEPLOYED === $res['outcome'], 'absolute style.css falls back to WP_CONTENT_DIR/themes when get_theme_root() is empty' );
TestWorkspace::remove_tree( $root . '/themes/demo' );

// 2. deploy_theme() install (stays inactive, preserves expected_identifier).
$reset_state( $root . '/themes', $root . '/tmp' );
$res = $runner->deploy_theme( 'demo', 'ref-1', $copy_zip( $zip_v1 ), new BranchDeploymentOptions( operation: 'install', subdirectory: 'demo', lock: new RecordingUpdaterLock() ) );
TestWorkspace::assert_that( Outcome::DEPLOYED === $res['outcome'] && 'default-theme' === get_stylesheet(), 'deploy_theme() install stays inactive' );

// 3. Stylesheet & input rejections (including zero byte limit and empty staging directory).
$noop = static function (): void {};
foreach ( array(
	'outside theme root'      => static fn () => $runner->deploy_theme( '/tmp/demo/style.css', 'ref', $noop ),
	'sibling prefix boundary' => static fn () => $runner->deploy_theme( $root . '/themes-demo/style.css', 'ref', $noop ),
	'symlink escape'          => static fn () => $runner->deploy_theme( $root . '/themes/linked/style.css', 'ref', $noop ),
	'non-style.css file'      => static fn () => $runner->deploy_theme( $root . '/themes/demo/index.php', 'ref', $noop ),
	'nested style.css'        => static fn () => $runner->deploy_theme( $root . '/themes/demo/sub/style.css', 'ref', $noop ),
	'dotdot traversal'        => static fn () => $runner->deploy_theme( $root . '/themes/demo/../demo/style.css', 'ref', $noop ),
	'relative slash path'     => static fn () => $runner->deploy_theme( 'demo/style.css', 'ref', $noop ),
	'invalid operation'       => static fn () => $runner->deploy_theme( 'demo', 'ref', $noop, new BranchDeploymentOptions( operation: 'remove' ) ),
	'empty staging dir'       => static fn () => $runner->deploy_theme( 'demo', 'ref', $noop, new BranchDeploymentOptions( staging_directory: '' ) ),
	'max bytes zero'          => static fn () => $runner->deploy_theme( 'demo', 'ref', $noop, new BranchDeploymentOptions( maximum_artifact_bytes: 0 ) ),
) as $label => $call ) {
	TestWorkspace::assert_throws( $call, InvalidArgumentException::class, 'expected InvalidArgumentException: ' . $label );
}

// 4. Missing installed theme refused on update (pre-lock and disappearing before locked).
$reset_state( $root . '/themes', $root . '/tmp' );
$dl   = false;
$lock = new RecordingUpdaterLock();
$res  = $runner->deploy_theme(
	'demo',
	'ref',
	static function () use ( &$dl ): void {
		$dl = true;
	},
	new BranchDeploymentOptions( lock: $lock )
);
TestWorkspace::assert_that( Outcome::POLICY_BLOCKED === $res['outcome'] && FailureReason::BASELINE_UNREADABLE === $res['reason'] && ! $dl && 0 === $lock->calls && 0 === $sim->executes, 'missing theme update refused before download, lock, or Core' );

WordPressStubState::$disk_themes['demo'] = '1.0.0';
$vanish_lock                             = new class() extends WordPressUpdaterLock {
	public function run( callable $operation ): mixed {
		WordPressStubState::$disk_themes = array();
		return $operation();
	}
};
$res                                     = $runner->deploy_theme( 'demo', 'ref-2', $copy_zip( $zip_v2 ), new BranchDeploymentOptions( subdirectory: 'demo', lock: $vanish_lock ) );
TestWorkspace::assert_that( Outcome::POLICY_BLOCKED === $res['outcome'] && FailureReason::BASELINE_UNREADABLE === $res['reason'] && 0 === $sim->executes, 'theme update refused when disappearing before locked phase' );

// 5. Stale pre-lock theme cache is refreshed with clear_update_cache=false before downgrade check.
$reset_state( $root . '/themes', $root . '/tmp' );
WP_Theme::$themes                        = array( 'demo' => '1.0.0' );
WordPressStubState::$disk_themes['demo'] = '9.0.0';
$lock                                    = new RecordingUpdaterLock();
$res                                     = $runner->deploy_theme( 'demo', 'ref-2', $copy_zip( $zip_v2 ), new BranchDeploymentOptions( subdirectory: 'demo', lock: $lock ) );
TestWorkspace::assert_that( Outcome::DOWNGRADE_BLOCKED === $res['outcome'] && 0 === $lock->calls && 1 === WordPressStubState::$theme_cache_clears, 'stale pre-lock theme cache is refreshed before downgrade check' );

// 6. Multisite support, allowedthemes continuity (success, failure rollback, asymmetric/legacy custom hosts), ms_is_switched() refusal, policy, and DISALLOW_FILE_MODS.
$reset_state( $root . '/themes', $root . '/tmp' );
WordPressStubState::$multisite     = true;
WP_Theme::$network_allowed['demo'] = true;
$res                               = $runner->deploy_theme( 'demo', 'ref-ms-stale', $copy_zip( $zip_v1 ), new BranchDeploymentOptions( operation: 'install', subdirectory: 'demo', lock: new RecordingUpdaterLock() ) );
TestWorkspace::assert_that( Outcome::DEPLOYED === $res['outcome'], 'multisite fresh theme install preserves pre-existing stale allowedthemes without false-positive ACTIVATION_STATE_CHANGED' );

$reset_state( $root . '/themes', $root . '/tmp' );
WordPressStubState::$multisite = true;
$sim->set_net_allow            = true;
$res                           = $runner->deploy_theme( 'demo', 'ref-ms-new-allow', $copy_zip( $zip_v1 ), new BranchDeploymentOptions( operation: 'install', subdirectory: 'demo', lock: new RecordingUpdaterLock() ) );
TestWorkspace::assert_that( Outcome::ACTIVATION_STATE_CHANGED === $res['outcome'], 'multisite fresh theme install that newly enables allowedthemes returns ACTIVATION_STATE_CHANGED' );

$reset_state( $root . '/themes', $root . '/tmp' );
WordPressStubState::$multisite           = true;
WordPressStubState::$disk_themes['demo'] = '1.0.0';
WP_Theme::$network_allowed['demo']       = true;
$sim->next_version                       = '2.0.0';
$res                                     = $runner->deploy_theme( 'demo', 'ref-ms-upd', $copy_zip( $zip_v2 ), new BranchDeploymentOptions( subdirectory: 'demo', lock: new RecordingUpdaterLock() ) );
TestWorkspace::assert_that( Outcome::DEPLOYED === $res['outcome'], 'multisite network-allowed theme update preserves network_active' );

$reset_state( $root . '/themes', $root . '/tmp' );
WordPressStubState::$multisite           = true;
WordPressStubState::$disk_themes['demo'] = '1.0.0';
WP_Theme::$network_allowed['demo']       = true;
$sim->set_net_allow                      = false;
$sim->next_version                       = '2.0.0';
$res                                     = $runner->deploy_theme( 'demo', 'ref-ms-drop', $copy_zip( $zip_v2 ), new BranchDeploymentOptions( subdirectory: 'demo', lock: new RecordingUpdaterLock() ) );
TestWorkspace::assert_that( Outcome::ACTIVATION_STATE_CHANGED === $res['outcome'], 'multisite theme update dropping allowedthemes returns ACTIVATION_STATE_CHANGED' );

// Failed update where network_active changed must return RESTORATION_UNCERTAIN/BASELINE_CHANGED instead of UPGRADER_FAILED.
$reset_state( $root . '/themes', $root . '/tmp' );
WordPressStubState::$multisite           = true;
WordPressStubState::$disk_themes['demo'] = '1.0.0';
WP_Theme::$network_allowed['demo']       = true;
$sim->set_net_allow                      = false;
$sim->fail_exec                          = true;
$res                                     = $runner->deploy_theme( 'demo', 'ref-ms-fail-flip', $copy_zip( $zip_v2 ), new BranchDeploymentOptions( subdirectory: 'demo', lock: new RecordingUpdaterLock() ) );
TestWorkspace::assert_that( Outcome::RESTORATION_UNCERTAIN === $res['outcome'] && FailureReason::BASELINE_CHANGED === $res['reason'], 'failed multisite update with changed network_active returns RESTORATION_UNCERTAIN/BASELINE_CHANGED' );

$reset_state( $root . '/themes', $root . '/tmp' );
WordPressStubState::$multisite = true;
WordPressStubState::$switched  = true;
TestWorkspace::assert_that( Outcome::POLICY_BLOCKED === $runner->deploy_theme( 'demo', 'ref', $noop )['outcome'], 'multisite switched blog context refused pre-lock' );

// Custom BranchHost proofs for defense-in-depth ms_is_switched(), legacy host omitting network_active, and fail-closed asymmetric network_active.
$reset_state( $root . '/themes', $root . '/tmp' );
WordPressStubState::$multisite = true;
$t_ins                         = new BranchTarget( 'theme', 'demo', 'install', 'demo' );
$h_sw                          = new ConfigurableBranchHost(
	PreparedArchive::download_and_validate( 'ref-ms-sw', $copy_zip( $zip_v1 ), $t_ins, $root . '/tmp' ),
	read_target: static fn (): ?array => null,
	lock: new class() extends WordPressUpdaterLock {
		public function run( callable $operation ): mixed {
			WordPressStubState::$switched = true;
			return $operation();
		}
	},
);
TestWorkspace::assert_that( Outcome::POLICY_BLOCKED === $runner->run( $t_ins, $h_sw ) && 0 === $h_sw->fence_calls && 0 === $sim->executes, 'execute_locked() refuses ms_is_switched() defense-in-depth for custom BranchHost' );

$reset_state( $root . '/themes', $root . '/tmp' );
WordPressStubState::$multisite     = true;
WP_Theme::$network_allowed['demo'] = true;
$h_leg                             = new ConfigurableBranchHost(
	PreparedArchive::download_and_validate( 'ref-ms-leg', $copy_zip( $zip_v1 ), $t_ins, $root . '/tmp' ),
	read_target: static fn ( string $p ): ?array => 'installed' === $p ? array(
		'identifier' => 'demo',
		'version'    => '1.0.0',
		'active'     => false,
	) : null,
);
TestWorkspace::assert_that( Outcome::DEPLOYED === $runner->run( $t_ins, $h_leg ), 'legacy custom BranchHost omitting network_active succeeds on Multisite install with stale allowedthemes' );

$reset_state( $root . '/themes', $root . '/tmp' );
WordPressStubState::$multisite = true;
$t_upd                         = new BranchTarget( 'theme', 'demo', 'update', 'demo', 'demo' );
$h_asy                         = new ConfigurableBranchHost(
	PreparedArchive::download_and_validate( 'ref-ms-asy', $copy_zip( $zip_v2 ), $t_upd, $root . '/tmp' ),
	read_target: static fn ( string $p ): array => 'installed' === $p ? array(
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
TestWorkspace::assert_that( Outcome::ACTIVATION_STATE_CHANGED === $runner->run( $t_upd, $h_asy ), 'asymmetric custom BranchHost dropping network_active fails closed with ACTIVATION_STATE_CHANGED' );

$reset_state( $root . '/themes', $root . '/tmp' );
WordPressStubState::$file_mods_allowed = false;
TestWorkspace::assert_that( Outcome::POLICY_BLOCKED === $runner->deploy_theme( 'demo', 'ref', $noop )['outcome'] && 'ran_branch_updater' === WordPressStubState::$file_mod_context, 'file_mod_allowed refused' );

$reset_state( $root . '/themes', $root . '/tmp' );
$res = $runner->deploy_theme( 'demo', 'ref', $noop, new BranchDeploymentOptions( operation: 'install' ) );
TestWorkspace::assert_that( Outcome::ARCHIVE_DOWNLOAD_FAILED === $res['outcome'] && FailureReason::ZIP_INVALID === $res['reason'], 'empty download returns ARCHIVE_DOWNLOAD_FAILED + ZIP_INVALID' );

$res = $runner->deploy_theme( 'demo', 'ref', static fn (): never => throw BranchFailure::host_outcome( 'provider_rate_limited' ), new BranchDeploymentOptions( operation: 'install' ) );
TestWorkspace::assert_that( 'provider_rate_limited' === $res['outcome'], 'host_outcome propagates cleanly' );

$caught = TestWorkspace::assert_throws(
	static fn () => $runner->deploy_theme( 'demo', 'ref', $copy_zip( $zip_v1 ), new BranchDeploymentOptions( operation: 'install', subdirectory: 'demo', lock: new RecordingUpdaterLock( BranchFailure::ambiguous( FailureReason::LOCK_STORAGE ) ) ) ),
	BranchFailure::class,
	'ambiguous BranchFailure escapes'
);
TestWorkspace::assert_that( $caught->ambiguous && FailureReason::LOCK_STORAGE === $caught->reason, 'ambiguous BranchFailure escapes' );

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- WordPress defines DISALLOW_FILE_MODS.
define( 'DISALLOW_FILE_MODS', true );
$reset_state( $root . '/themes', $root . '/tmp' );
TestWorkspace::assert_that( Outcome::POLICY_BLOCKED === $runner->deploy_theme( 'demo', 'ref', $noop )['outcome'], 'DISALLOW_FILE_MODS refused via wp_is_file_mod_allowed' );
WordPressStubState::$file_mods_allowed = true;
$res                                   = $runner->deploy_theme( 'demo', 'ref', $noop, new BranchDeploymentOptions( operation: 'install' ) );
TestWorkspace::assert_that( Outcome::ARCHIVE_DOWNLOAD_FAILED === $res['outcome'] && 'ran_branch_updater' === WordPressStubState::$file_mod_context, 'wp_is_file_mod_allowed(ran_branch_updater) can override DISALLOW_FILE_MODS' );

echo "PASS 1.0 runner deploy_theme() entrypoint, containment, cache refresh, missing-target, and policy proofs\n";
