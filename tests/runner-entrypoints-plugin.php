<?php
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Standalone process-local variables never enter WordPress runtime; declarations remain checked.
/**
 * Standalone proofs for BranchDeploymentRunner::deploy_plugin().
 *
 * Covers containment, cache refresh, missing-target refusal, Multisite network_active
 * continuity, file-mod policy, and ambiguous failure escalation.
 */

declare(strict_types=1);

require dirname( __DIR__ ) . '/vendor/autoload.php';
require_once __DIR__ . '/Support/wordpress-function-stubs.php';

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

$workspace = TestWorkspace::create( 'ran-branch-entrypoints-plugin' );
$root      = $workspace->root();
foreach ( array( 'tmp', 'plugins/demo', 'plugins-demo', 'outside' ) as $dir ) {
	$workspace->make_dir( $dir );
}
$workspace->write_file( 'outside/demo.php', "<?php\n" );
symlink( $root . '/outside', $root . '/plugins/linked' );
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- WordPress defines WP_PLUGIN_DIR.
define( 'WP_PLUGIN_DIR', $root . '/plugins' );

$copy_zip = static function ( string $source, ?string &$seen_dest = null ): Closure {
	return static function ( string $dest, int $max ) use ( $source, &$seen_dest ): void {
		unset( $max );
		$seen_dest = $dest;
		copy( $source, $dest );
	};
};

$sim         = new class() {
	public int $executes         = 0;
	public bool $activate        = false;
	public ?bool $set_net_active = null;
	public string $next_version  = '1.0.0';
	public string $next_file     = 'demo/demo.php';
};
$reset_state = static function ( string $temp_dir ) use ( $sim ): void {
	WordPressStubState::reset( temp_dir: $temp_dir );
	$sim->executes       = 0;
	$sim->activate       = false;
	$sim->set_net_active = null;
	$sim->next_version   = '1.0.0';
	$sim->next_file      = 'demo/demo.php';
};

$zip_v1 = $workspace->make_zip( array( 'repository/demo/demo.php' => "<?php\n/*\nPlugin Name: Demo\nVersion: 1.0.0\n*/\n" ), 'p1.zip' );
$zip_v2 = $workspace->make_zip( array( 'repository/demo/demo.php' => "<?php\n/*\nPlugin Name: Demo\nVersion: 2.0.0\n*/\n" ), 'p2.zip' );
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
				$extra['plugin'] = $sim->next_file;
			}
			WordPressStubState::apply_filters( 'upgrader_pre_download', false, $archive_path, null, $extra );
			WordPressStubState::$disk_plugins[ $sim->next_file ] = array( 'Version' => $sim->next_version );
			if ( $sim->activate ) {
				WordPressStubState::$active_plugins[] = $sim->next_file;
			}
			if ( true === $sim->set_net_active ) {
				WordPressStubState::$network_active_plugins[] = $sim->next_file;
			} elseif ( false === $sim->set_net_active ) {
				WordPressStubState::$network_active_plugins = array_values(
					array_filter(
						WordPressStubState::$network_active_plugins,
						static fn ( string $entry ): bool => $sim->next_file !== $entry
					)
				);
			}
			WordPressStubState::do_action( 'upgrader_process_complete', new stdClass(), $extra );
			return true;
		}
	),
	$root . '/.maintenance',
	static fn ( BranchTarget $target ): string => $root . '/plugins/' . $target->slug
);

// 1. 3-arg deploy_plugin() update with default staging dir + active state preservation + absolute WP_PLUGIN_DIR path.
$seen = null;
$reset_state( $root . '/tmp/' );
WordPressStubState::$disk_plugins['demo/demo.php'] = array( 'Version' => '1.0.0' );
WordPressStubState::$active_plugins                = array( 'demo/demo.php' );
$sim->next_version                                 = '2.0.0';
$lock = new RecordingUpdaterLock();
$res  = $runner->deploy_plugin( 'demo/demo.php', 'ref-2', $copy_zip( $zip_v2, $seen ), new BranchDeploymentOptions( subdirectory: 'demo', lock: $lock ) );
TestWorkspace::assert_that(
	Outcome::DEPLOYED === $res['outcome'] && null === $res['reason'] && ! $res['cleanup_failed']
		&& '2.0.0' === WordPressStubState::plugin_version( 'demo/demo.php' )
		&& is_plugin_active( 'demo/demo.php' ) && 1 === $lock->calls
		&& is_string( $seen ) && 1 === preg_match( '/\A' . preg_quote( realpath( $root . '/tmp' ) . DIRECTORY_SEPARATOR . 'ran-branch-updater-', '/' ) . '[0-9a-f]{32}' . preg_quote( DIRECTORY_SEPARATOR, '/' ) . '/', $seen ) && ! is_dir( dirname( $seen ) ),
	'3-arg deploy_plugin() update uses default staging dir, preserves active state, and deploys v2.0.0'
);

$abs_file          = $workspace->write_file( 'plugins/demo/demo.php', "<?php\n" );
$sim->next_version = '2.0.0';
$res               = $runner->deploy_plugin( $abs_file, 'ref-abs', $copy_zip( $zip_v2 ), new BranchDeploymentOptions( subdirectory: 'demo', lock: new RecordingUpdaterLock() ) );
TestWorkspace::assert_that( Outcome::DEPLOYED === $res['outcome'], 'absolute WP_PLUGIN_DIR path normalizes cleanly on update' );
TestWorkspace::remove_tree( $root . '/plugins/demo' );

// 2. deploy_plugin() install: bare slug + slug/file.php deriving expected_identifier + stays inactive + unexpected activation.
$reset_state( $root . '/tmp' );
$res = $runner->deploy_plugin( 'demo', 'ref-1', $copy_zip( $zip_v1 ), new BranchDeploymentOptions( operation: 'install', subdirectory: 'demo', lock: new RecordingUpdaterLock() ) );
TestWorkspace::assert_that( Outcome::DEPLOYED === $res['outcome'] && ! is_plugin_active( 'demo/demo.php' ), 'install with bare slug stays inactive' );

$reset_state( $root . '/tmp' );
$res = $runner->deploy_plugin( 'demo/wrong.php', 'ref-1', $copy_zip( $zip_v1 ), new BranchDeploymentOptions( operation: 'install', subdirectory: 'demo', lock: new RecordingUpdaterLock() ) );
TestWorkspace::assert_that( Outcome::ARCHIVE_DOWNLOAD_FAILED === $res['outcome'] && FailureReason::IDENTITY_MISMATCH === $res['reason'], 'install with slug/file.php derives expected_identifier' );

$reset_state( $root . '/tmp' );
$sim->activate = true;
$res           = $runner->deploy_plugin( 'demo', 'ref-1', $copy_zip( $zip_v1 ), new BranchDeploymentOptions( operation: 'install', subdirectory: 'demo', lock: new RecordingUpdaterLock() ) );
TestWorkspace::assert_that( Outcome::ACTIVATION_STATE_CHANGED === $res['outcome'], 'unexpected activation on install is caught' );

// 3. Input validation & containment rejections (including zero byte limit and empty staging directory).
$noop = static function (): void {};
foreach ( array(
	'bare slug on update'     => static fn () => $runner->deploy_plugin( 'demo', 'ref', $noop ),
	'outside WP_PLUGIN_DIR'   => static fn () => $runner->deploy_plugin( '/tmp/demo/demo.php', 'ref', $noop ),
	'sibling prefix boundary' => static fn () => $runner->deploy_plugin( $root . '/plugins-demo/demo.php', 'ref', $noop ),
	'symlink escape'          => static fn () => $runner->deploy_plugin( $root . '/plugins/linked/demo.php', 'ref', $noop ),
	'dotdot traversal abs'    => static fn () => $runner->deploy_plugin( $root . '/plugins/demo/../demo/demo.php', 'ref', $noop ),
	'dotdot traversal rel'    => static fn () => $runner->deploy_plugin( '../demo/demo.php', 'ref', $noop ),
	'nested plugin path'      => static fn () => $runner->deploy_plugin( 'a/b/c.php', 'ref', $noop ),
	'invalid operation'       => static fn () => $runner->deploy_plugin( 'demo/demo.php', 'ref', $noop, new BranchDeploymentOptions( operation: 'delete' ) ),
	'empty staging dir'       => static fn () => $runner->deploy_plugin( 'demo/demo.php', 'ref', $noop, new BranchDeploymentOptions( staging_directory: '   ' ) ),
	'max bytes zero'          => static fn () => $runner->deploy_plugin( 'demo/demo.php', 'ref', $noop, new BranchDeploymentOptions( maximum_artifact_bytes: 0 ) ),
) as $label => $call ) {
	TestWorkspace::assert_throws( $call, InvalidArgumentException::class, 'expected InvalidArgumentException: ' . $label );
}

// 4. Missing installed plugin refused on update (even with stale pre-lock cache), wrong mainfile while demo/old.php is active, and disappearance before lock.
foreach ( array(
	'missing plugin'     => array(),
	'different mainfile' => array( 'demo/old.php' => array( 'Version' => '9.0.0' ) ),
) as $label => $disk ) {
	$reset_state( $root . '/tmp' );
	WordPressStubState::$cached_plugins = array( 'demo/demo.php' => array( 'Version' => '1.0.0' ) );
	WordPressStubState::$disk_plugins   = $disk;
	WordPressStubState::$active_plugins = array_keys( $disk );
	$dl                                 = false;
	$lock                               = new RecordingUpdaterLock();
	$res                                = $runner->deploy_plugin(
		'demo/demo.php',
		'ref',
		static function () use ( &$dl ): void {
			$dl = true;
		},
		new BranchDeploymentOptions( lock: $lock )
	);
	TestWorkspace::assert_that(
		Outcome::POLICY_BLOCKED === $res['outcome'] && FailureReason::BASELINE_UNREADABLE === $res['reason']
			&& ! $dl && 0 === $lock->calls && 0 === $sim->executes && 1 === WordPressStubState::$plugin_cache_clears,
		'missing target update refused (' . $label . ') after pre-lock cache refresh before download, lock, or Core'
	);
}
$reset_state( $root . '/tmp' );
WordPressStubState::$disk_plugins['demo/demo.php'] = array( 'Version' => '1.0.0' );
$vanish_lock                                       = new class() extends WordPressUpdaterLock {
	public function run( callable $operation ): mixed {
		WordPressStubState::$disk_plugins = array();
		return $operation();
	}
};
$res = $runner->deploy_plugin( 'demo/demo.php', 'ref-2', $copy_zip( $zip_v2 ), new BranchDeploymentOptions( subdirectory: 'demo', lock: $vanish_lock ) );
TestWorkspace::assert_that( Outcome::POLICY_BLOCKED === $res['outcome'] && FailureReason::BASELINE_UNREADABLE === $res['reason'] && 0 === $sim->executes, 'update refused when plugin disappears before locked phase' );

// 5. Stale pre-lock plugin cache is refreshed before pre-lock downgrade check.
$reset_state( $root . '/tmp' );
WordPressStubState::$cached_plugins = array( 'demo/demo.php' => array( 'Version' => '1.0.0' ) );
WordPressStubState::$disk_plugins   = array( 'demo/demo.php' => array( 'Version' => '9.0.0' ) );
$lock                               = new RecordingUpdaterLock();
$res                                = $runner->deploy_plugin( 'demo/demo.php', 'ref-2', $copy_zip( $zip_v2 ), new BranchDeploymentOptions( subdirectory: 'demo', lock: $lock ) );
TestWorkspace::assert_that( Outcome::DOWNGRADE_BLOCKED === $res['outcome'] && 0 === $lock->calls && 1 === WordPressStubState::$plugin_cache_clears, 'stale pre-lock plugin cache is refreshed before downgrade check' );

// 6. Multisite support, network_active continuity, ms_is_switched() refusal, policy, empty download, host_outcome, ambiguous rethrow, and >1 plugin files on install.
$reset_state( $root . '/tmp' );
WordPressStubState::$multisite = true;
$res                           = $runner->deploy_plugin( 'demo', 'ref-ms-1', $copy_zip( $zip_v1 ), new BranchDeploymentOptions( operation: 'install', subdirectory: 'demo', lock: new RecordingUpdaterLock() ) );
TestWorkspace::assert_that( Outcome::DEPLOYED === $res['outcome'] && ! is_plugin_active_for_network( 'demo/demo.php' ), 'multisite unswitched plugin install succeeds and stays inactive' );

$reset_state( $root . '/tmp' );
WordPressStubState::$multisite = true;
$sim->set_net_active           = true;
$res                           = $runner->deploy_plugin( 'demo', 'ref-ms-net', $copy_zip( $zip_v1 ), new BranchDeploymentOptions( operation: 'install', subdirectory: 'demo', lock: new RecordingUpdaterLock() ) );
TestWorkspace::assert_that( Outcome::ACTIVATION_STATE_CHANGED === $res['outcome'], 'multisite plugin install ending network-active returns ACTIVATION_STATE_CHANGED' );

$reset_state( $root . '/tmp' );
WordPressStubState::$multisite                     = true;
WordPressStubState::$disk_plugins['demo/demo.php'] = array( 'Version' => '1.0.0' );
WordPressStubState::$network_active_plugins        = array( 'demo/demo.php' );
$sim->next_version                                 = '2.0.0';
$res = $runner->deploy_plugin( 'demo/demo.php', 'ref-ms-2', $copy_zip( $zip_v2 ), new BranchDeploymentOptions( subdirectory: 'demo', lock: new RecordingUpdaterLock() ) );
TestWorkspace::assert_that( Outcome::DEPLOYED === $res['outcome'] && is_plugin_active_for_network( 'demo/demo.php' ), 'multisite network-active plugin update preserves network_active' );

$reset_state( $root . '/tmp' );
WordPressStubState::$multisite                     = true;
WordPressStubState::$disk_plugins['demo/demo.php'] = array( 'Version' => '1.0.0' );
WordPressStubState::$active_plugins                = array( 'demo/demo.php' );
WordPressStubState::$network_active_plugins        = array( 'demo/demo.php' );
$sim->set_net_active                               = false;
$sim->next_version                                 = '2.0.0';
$res = $runner->deploy_plugin( 'demo/demo.php', 'ref-ms-flip', $copy_zip( $zip_v2 ), new BranchDeploymentOptions( subdirectory: 'demo', lock: new RecordingUpdaterLock() ) );
TestWorkspace::assert_that( Outcome::ACTIVATION_STATE_CHANGED === $res['outcome'], 'multisite plugin update dropping network_active while staying blog-active returns ACTIVATION_STATE_CHANGED' );

$reset_state( $root . '/tmp' );
WordPressStubState::$multisite = true;
WordPressStubState::$switched  = true;
TestWorkspace::assert_that( Outcome::POLICY_BLOCKED === $runner->deploy_plugin( 'demo/demo.php', 'ref', $noop )['outcome'], 'multisite switched blog context refused pre-lock' );
$reset_state( $root . '/tmp' );
WordPressStubState::$file_mods_allowed = false;
TestWorkspace::assert_that( Outcome::POLICY_BLOCKED === $runner->deploy_plugin( 'demo/demo.php', 'ref', $noop )['outcome'] && 'ran_branch_updater' === WordPressStubState::$file_mod_context, 'file_mod_allowed refused' );
$reset_state( $root . '/tmp' );
$res = $runner->deploy_plugin( 'demo', 'ref', $noop, new BranchDeploymentOptions( operation: 'install' ) );
TestWorkspace::assert_that( Outcome::ARCHIVE_DOWNLOAD_FAILED === $res['outcome'] && FailureReason::ZIP_INVALID === $res['reason'], 'empty download returns ARCHIVE_DOWNLOAD_FAILED + ZIP_INVALID' );
$res = $runner->deploy_plugin( 'demo', 'ref', static fn (): never => throw BranchFailure::host_outcome( 'provider_rate_limited', null, 'http_429' ), new BranchDeploymentOptions( operation: 'install' ) );
TestWorkspace::assert_that( 'provider_rate_limited' === $res['outcome'] && 'http_429' === $res['detail'], 'host_outcome propagates cleanly' );
$caught = TestWorkspace::assert_throws(
	static fn () => $runner->deploy_plugin( 'demo', 'ref', $copy_zip( $zip_v1 ), new BranchDeploymentOptions( operation: 'install', subdirectory: 'demo', lock: new RecordingUpdaterLock( BranchFailure::ambiguous( FailureReason::LOCK_STORAGE ) ) ) ),
	BranchFailure::class,
	'ambiguous BranchFailure escapes'
);
TestWorkspace::assert_that( $caught->ambiguous && FailureReason::LOCK_STORAGE === $caught->reason, 'ambiguous BranchFailure escapes' );
$reset_state( $root . '/tmp' );
WordPressStubState::$disk_plugins = array(
	'demo/a.php' => array( 'Version' => '1.0.0' ),
	'demo/b.php' => array( 'Version' => '1.0.0' ),
);
$res                              = $runner->deploy_plugin( 'demo', 'ref', $noop, new BranchDeploymentOptions( operation: 'install', expected_identifier: 'demo/a.php' ) );
TestWorkspace::assert_that( Outcome::POLICY_BLOCKED === $res['outcome'] && FailureReason::MULTIPLE_PLUGINS === $res['reason'], '>1 plugin files in target folder fail closed on install' );
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- WordPress defines DISALLOW_FILE_MODS.
define( 'DISALLOW_FILE_MODS', true );
$reset_state( $root . '/tmp' );
TestWorkspace::assert_that( Outcome::POLICY_BLOCKED === $runner->deploy_plugin( 'demo/demo.php', 'ref', $noop )['outcome'], 'DISALLOW_FILE_MODS refused via wp_is_file_mod_allowed' );
WordPressStubState::$file_mods_allowed = true;
$res                                   = $runner->deploy_plugin( 'demo', 'ref', $noop, new BranchDeploymentOptions( operation: 'install' ) );
TestWorkspace::assert_that( Outcome::ARCHIVE_DOWNLOAD_FAILED === $res['outcome'] && 'ran_branch_updater' === WordPressStubState::$file_mod_context, 'wp_is_file_mod_allowed(ran_branch_updater) can override DISALLOW_FILE_MODS' );

echo "PASS 1.0 runner deploy_plugin() entrypoint, containment, cache refresh, missing-target, and policy proofs\n";
