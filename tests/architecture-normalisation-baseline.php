<?php
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Standalone process-local variables never enter WordPress runtime; declarations remain checked.
/**
 * Standalone lifecycle sequence, stateless reuse, downgrade/SemVer, maintenance, and postcondition proofs.
 *
 * Exercises BranchDeploymentRunner ordering and outcome classification through ConfigurableBranchHost.
 */

declare(strict_types=1);

require dirname( __DIR__ ) . '/vendor/autoload.php';
require_once __DIR__ . '/Support/WordPressErrorStub.php';

use RAN\WPBranchUpdater\V1\Archive\PreparedArchive;
use RAN\WPBranchUpdater\V1\Runtime\BranchDeploymentRunner;
use RAN\WPBranchUpdater\V1\Runtime\BranchTarget;
use RAN\WPBranchUpdater\V1\Runtime\FailureReason;
use RAN\WPBranchUpdater\V1\Runtime\Outcome;
use RAN\WPBranchUpdater\V1\Tests\Support\ConfigurableBranchHost;
use RAN\WPBranchUpdater\V1\Tests\Support\TestWorkspace;
use RAN\WPBranchUpdater\V1\WordPress\WordPressCorePackageExecutor;

final class RAN_WP_Branch_Updater_ArchHooks {
	/** @var array<string,callable> */
	public static array $filters = array();
	/** @var array<string,callable> */
	public static array $actions = array();
}

// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound, Generic.CodeAnalysis.UnusedFunctionParameter.Found, Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- WordPress hook stubs for standalone runner sequence proof.
function add_filter( string $hook_name, callable $callback, int $priority = 10, int $accepted_args = 1 ): bool {
	RAN_WP_Branch_Updater_ArchHooks::$filters[ $hook_name ] = $callback;
	return true;
}
// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound, Generic.CodeAnalysis.UnusedFunctionParameter.Found, Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- WordPress hook stubs for standalone runner sequence proof.
function remove_filter( string $hook_name, callable $callback, int $priority = 10 ): bool {
	unset( RAN_WP_Branch_Updater_ArchHooks::$filters[ $hook_name ] );
	return true;
}
// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound, Generic.CodeAnalysis.UnusedFunctionParameter.Found, Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- WordPress hook stubs for standalone runner sequence proof.
function add_action( string $hook_name, callable $callback, int $priority = 10, int $accepted_args = 1 ): bool {
	RAN_WP_Branch_Updater_ArchHooks::$actions[ $hook_name ] = $callback;
	return true;
}
// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound, Generic.CodeAnalysis.UnusedFunctionParameter.Found, Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- WordPress hook stubs for standalone runner sequence proof.
function remove_action( string $hook_name, callable $callback, int $priority = 10 ): bool {
	unset( RAN_WP_Branch_Updater_ArchHooks::$actions[ $hook_name ] );
	return true;
}
/** @param callable|string|array<int,mixed>|false $callback */
// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound, Generic.CodeAnalysis.UnusedFunctionParameter.Found, Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- WordPress hook stubs for standalone runner sequence proof.
function has_action( string $hook_name, callable|string|array|false $callback = false ): int|false {
	return isset( RAN_WP_Branch_Updater_ArchHooks::$actions[ $hook_name ] ) ? 10 : false;
}

$workspace   = TestWorkspace::create( 'ran-branch-arch-runner' );
$custody     = $workspace->make_dir( 'custody' );
$plugins_dir = $workspace->make_dir( 'plugins' );
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- WordPress defines WP_PLUGIN_DIR for standalone target-path proofs.
define( 'WP_PLUGIN_DIR', $plugins_dir );

$source_zip = $workspace->make_zip(
	array( 'repository/demo/demo.php' => "<?php\n/*\nPlugin Name: Demo\nVersion: 1.2.3\n*/\n" ),
	'plugin.zip'
);

$make_archive = static fn( BranchTarget $t, string $ref = 'abc123' ): PreparedArchive => PreparedArchive::download_and_validate(
	$ref,
	static function ( string $dest, int $max ) use ( $source_zip ): void {
		unset( $max );
		copy( $source_zip, $dest );
	},
	$t,
	$custody
);

$active_v1 = array(
	'identifier' => 'demo/demo.php',
	'version'    => '1.0.0',
	'active'     => true,
);
$active_v2 = array(
	'identifier' => 'demo/demo.php',
	'version'    => '1.2.3',
	'active'     => true,
);

$core_success = static function ( string $action, string $type, string $archive_path, ?object $offer ): mixed {
	unset( $offer );
	$extra = array(
		'type'   => $type,
		'action' => $action,
	);
	if ( 'update' === $action ) {
		$extra[ $type ] = 'plugin' === $type ? 'demo/demo.php' : 'demo';
	}
	$pre = RAN_WP_Branch_Updater_ArchHooks::$filters['upgrader_pre_download'] ?? null;
	if ( is_callable( $pre ) ) {
		$reply = $pre( false, $archive_path, null, $extra );
		if ( $reply !== $archive_path ) {
			return $reply;
		}
	}
	$complete = RAN_WP_Branch_Updater_ArchHooks::$actions['upgrader_process_complete'] ?? null;
	if ( is_callable( $complete ) ) {
		$complete( new stdClass(), $extra );
	}
	return true;
};

$target = new BranchTarget( 'plugin', 'demo', 'update', 'demo', 'demo/demo.php' );
$runner = new BranchDeploymentRunner(
	new WordPressCorePackageExecutor( $core_success ),
	$workspace->path( '.maintenance' ),
	static fn ( BranchTarget $t ): string => $plugins_dir . '/' . $t->slug
);

// 1. Exact ordering on successful update.
$host    = new ConfigurableBranchHost( static fn (): PreparedArchive => $make_archive( $target ), pre_lock: $active_v1, locked: $active_v1, installed: $active_v2, restored: $active_v1 );
$outcome = $runner->run( $target, $host );
TestWorkspace::assert_that( Outcome::DEPLOYED === $outcome && Outcome::DEPLOYED === $host->outcome, 'successful update returns Outcome::DEPLOYED' );
TestWorkspace::assert_that(
	array(
		'host.policy.initial',
		'host.read:pre_lock',
		'host.acquire',
		'host.resolved:abc123',
		'host.verify_head',
		'host.lock.enter',
		'host.read:locked',
		'host.policy.locked',
		'host.fence',
		'host.read:installed',
		'host.lock.exit',
		'host.finish:deployed',
	) === $host->events,
	'successful update sequence ordering is exact'
);
TestWorkspace::assert_that( array() === glob( $custody . '/*' ), 'successful update cleans up staged archive' );

// 2. Stateless runner can run a second deployment cleanly (install + adopt_managed).
$install_target = new BranchTarget( 'plugin', 'demo', 'install', 'demo', expected_identifier: 'demo/demo.php' );
$install_host   = new ConfigurableBranchHost(
	static fn (): PreparedArchive => $make_archive( $install_target ),
	pre_lock: null,
	locked: null,
	installed: array(
		'identifier' => 'demo/demo.php',
		'version'    => '1.2.3',
		'active'     => false,
	),
	restored: $active_v1,
);
$install_out    = $runner->run( $install_target, $install_host );
TestWorkspace::assert_that( Outcome::DEPLOYED === $install_out && in_array( 'host.adopt:demo/demo.php', $install_host->events, true ), 'stateless runner executes second deployment and passes installed identifier to adopt_managed' );

// 3. Downgrade blocked unless allow_downgrade=true with matching selected_commit.
$newer = array(
	'identifier' => 'demo/demo.php',
	'version'    => '2.0.0',
	'active'     => true,
);
foreach ( array( 40, 64 ) as $len ) {
	$commit       = str_repeat( 'a', $len );
	$no_downgrade = new BranchTarget( 'plugin', 'demo', 'update', 'demo', 'demo/demo.php', selected_commit: $commit, allow_downgrade: false );
	$blocked_host = new ConfigurableBranchHost( static fn (): PreparedArchive => $make_archive( $no_downgrade, $commit ), pre_lock: $newer, locked: $newer, installed: $active_v2, restored: $active_v1 );
	TestWorkspace::assert_that( Outcome::DOWNGRADE_BLOCKED === $runner->run( $no_downgrade, $blocked_host ), 'selected_commit without allow_downgrade still blocks downgrade' );

	$allow_target = new BranchTarget( 'plugin', 'demo', 'update', 'demo', 'demo/demo.php', selected_commit: $commit, allow_downgrade: true );
	$ok_host      = new ConfigurableBranchHost( static fn (): PreparedArchive => $make_archive( $allow_target, $commit ), pre_lock: $newer, locked: $newer, installed: $active_v2, restored: $active_v1 );
	TestWorkspace::assert_that( Outcome::DEPLOYED === $runner->run( $allow_target, $ok_host ), 'allow_downgrade=true with matching selected_commit deploys older version' );

	$mismatch_host = new ConfigurableBranchHost( static fn (): PreparedArchive => $make_archive( $allow_target, str_repeat( 'b', $len ) ), pre_lock: $newer, locked: $newer, installed: $active_v2, restored: $active_v1 );
	TestWorkspace::assert_that( Outcome::PROVIDER_FAILED === $runner->run( $allow_target, $mismatch_host ) && FailureReason::REF_MISMATCH === $mismatch_host->reason, 'mismatched resolved_ref refuses rollback with REF_MISMATCH' );
}

// 3b. SemVer-safe downgrade check: prereleases (-pre.1/-preview.1/-1), case-insensitive prereleases, zero-padded cores (1.2 == 1.2.0), and +build metadata.
$make_version_arch = static function ( BranchTarget $t, string $version, string $ref = 'abc123' ) use ( $workspace, $custody ): PreparedArchive {
	$path = $workspace->make_zip( array( 'repository/demo/demo.php' => "<?php\n/*\nPlugin Name: Demo\nVersion: " . $version . "\n*/\n" ) );
	return PreparedArchive::download_and_validate(
		$ref,
		static function ( string $dest, int $max ) use ( $path ): void {
			unset( $max );
			copy( $path, $dest );
		},
		$t,
		$custody
	);
};
foreach ( array(
	array( '1.0.0-pre.1', '1.0.0', Outcome::DOWNGRADE_BLOCKED ),
	array( '1.0.0-preview.1', '1.0.0', Outcome::DOWNGRADE_BLOCKED ),
	array( '1.0.0-1', '1.0.0', Outcome::DOWNGRADE_BLOCKED ),
	array( '1.0.0-0', '1.0.0', Outcome::DOWNGRADE_BLOCKED ),
	array( '1.0.0-pre..1', '1.0.0', Outcome::DOWNGRADE_BLOCKED ),
	array( '1.0.0_pre.1', '1.0.0', Outcome::DOWNGRADE_BLOCKED ),
	array( '1.0.0-alpha.1', '1.0.0-BETA.2', Outcome::DOWNGRADE_BLOCKED ),
	array( '1.0.0-ALPHA.2', '1.0.0-beta.1', Outcome::DOWNGRADE_BLOCKED ),
	array( '1.0.0-alpha.2', '1.0.0-alpha.10', Outcome::DOWNGRADE_BLOCKED ),
	array( '1.0.0-1', '1.0.0-alpha', Outcome::DOWNGRADE_BLOCKED ),
	array( '1.0.0-alpha', '1.0.0-alpha.1', Outcome::DOWNGRADE_BLOCKED ),
	array( '1.2.0-pre.1', '1.2', Outcome::DOWNGRADE_BLOCKED ),
	array( '1.0.0-pre.1', '1.0.0+build.42', Outcome::DOWNGRADE_BLOCKED ),
	array( '1.0.0-BETA.2', '1.0.0-alpha.1', Outcome::DEPLOYED ),
	array( '1.0.0-alpha.10', '1.0.0-alpha.2', Outcome::DEPLOYED ),
	array( '1.0.0', '1.0.0-pre.1', Outcome::DEPLOYED ),
	array( '1.2', '1.2.0', Outcome::DEPLOYED ),
	array( '1.2.0', '1.2', Outcome::DEPLOYED ),
	array( '1.0.0', '1.0.0+build.42', Outcome::DEPLOYED ),
	array( '1.0.0', '1.0.0+20130313-sha.1', Outcome::DEPLOYED ),
	array( '1.0.0-alpha.1', '1.0.0-alpha.1+build.9', Outcome::DEPLOYED ),
	array( '1.0.0-beta10', '1.0.0-beta9', Outcome::DEPLOYED ),
	array( '1.0.0-beta9', '1.0.0-beta10', Outcome::DOWNGRADE_BLOCKED ),
	array( '1.0-RC10', '1.0-RC9', Outcome::DEPLOYED ),
	array( '1.0-RC9', '1.0-RC10', Outcome::DOWNGRADE_BLOCKED ),
	array( '1.0beta10', '1.0beta2', Outcome::DEPLOYED ),
	array( '1.0beta2', '1.0beta10', Outcome::DOWNGRADE_BLOCKED ),
	array( '1.0-beta.2', '1.0-beta1', Outcome::DEPLOYED ),
	array( '1.0-beta-10', '1.0-beta-2', Outcome::DEPLOYED ),
	array( '1.0-alpha', '1.0-dev', Outcome::DEPLOYED ),
	array( '1.0-dev', '1.0-alpha', Outcome::DOWNGRADE_BLOCKED ),
	array( '1.0-beta1', '1.0-nightly', Outcome::DEPLOYED ),
	array( 'v1.0.0-pre.1', 'v1.0.0', Outcome::DOWNGRADE_BLOCKED ),
	array( 'v2.0.0', '1.0.0', Outcome::DEPLOYED ),
	array( '1.0.0-99999999999999999999999', '1.0.0-100000000000000000000000', Outcome::DOWNGRADE_BLOCKED ),
	array( '1.0.0-100000000000000000000000', '1.0.0-99999999999999999999999', Outcome::DEPLOYED ),
	array( '0.0.1', '', Outcome::DEPLOYED ),
) as [$candidate_ver, $installed_ver, $expected_ver_outcome] ) {
	$snap_base = array(
		'identifier' => 'demo/demo.php',
		'version'    => $installed_ver,
		'active'     => true,
	);
	$snap_next = array(
		'identifier' => 'demo/demo.php',
		'version'    => $candidate_ver,
		'active'     => true,
	);
	$ver_host  = new ConfigurableBranchHost(
		static fn (): PreparedArchive => $make_version_arch( $target, $candidate_ver ),
		pre_lock: $snap_base,
		locked: $snap_base,
		installed: $snap_next,
		restored: $active_v1,
	);
	TestWorkspace::assert_that(
		$expected_ver_outcome === $runner->run( $target, $ver_host ),
		'SemVer downgrade policy: ' . $candidate_ver . ' over ' . $installed_ver . ' expects ' . $expected_ver_outcome->value
	);
}
$pre_commit       = str_repeat( 'c', 40 );
$allow_pre_target = new BranchTarget( 'plugin', 'demo', 'update', 'demo', 'demo/demo.php', selected_commit: $pre_commit, allow_downgrade: true );
$allow_pre_base   = array(
	'identifier' => 'demo/demo.php',
	'version'    => '1.0.0',
	'active'     => true,
);
$allow_pre_next   = array(
	'identifier' => 'demo/demo.php',
	'version'    => '1.0.0-pre.1',
	'active'     => true,
);
TestWorkspace::assert_that(
	Outcome::DEPLOYED === $runner->run(
		$allow_pre_target,
		new ConfigurableBranchHost(
			static fn (): PreparedArchive => $make_version_arch( $allow_pre_target, '1.0.0-pre.1', $pre_commit ),
			pre_lock: $allow_pre_base,
			locked: $allow_pre_base,
			installed: $allow_pre_next,
			restored: $active_v1,
		)
	),
	'explicit allow_downgrade with selected_commit permits 1.0.0-pre.1 over 1.0.0'
);

// 4. Maintenance active pre-mutation and remaining post-mutation via constructor $maintenance_path override.
$maint_file = $workspace->write_file( '.maintenance', '<?php $upgrading = time();' );
$maint_host = new ConfigurableBranchHost( static fn (): PreparedArchive => $make_archive( $target ), pre_lock: $active_v1, locked: $active_v1, installed: $active_v2, restored: $active_v1 );
TestWorkspace::assert_that(
	Outcome::DEPLOYMENT_MAINTENANCE_ACTIVE === $runner->run( $target, $maint_host )
		&& FailureReason::PREFLIGHT_MAINTENANCE_ACTIVE === $maint_host->reason
		&& ! in_array( 'host.fence', $maint_host->events, true ),
	'pre-mutation maintenance blocks before fence'
);
// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove maintenance marker before lingering-marker proof.
unlink( $maint_file );

$post_maint_runner = new BranchDeploymentRunner(
	new WordPressCorePackageExecutor(
		static function ( string $action, string $type, string $archive_path, ?object $offer ) use ( $workspace, $core_success ): mixed {
			$res = $core_success( $action, $type, $archive_path, $offer );
			$workspace->write_file( '.maintenance', '<?php $upgrading = time();' );
			return $res;
		}
	),
	$workspace->path( '.maintenance' ),
	static fn ( BranchTarget $t ): string => $plugins_dir . '/' . $t->slug
);
$post_maint_host   = new ConfigurableBranchHost( static fn (): PreparedArchive => $make_archive( $target ), pre_lock: $active_v1, locked: $active_v1, installed: $active_v2, restored: $active_v1 );
TestWorkspace::assert_that( Outcome::MAINTENANCE_REMAINING === $post_maint_runner->run( $target, $post_maint_host ), 'post-mutation lingering .maintenance settles as MAINTENANCE_REMAINING' );
// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove lingering maintenance marker.
unlink( $maint_file );

// 5. Postconditions: version mismatch, activation drift, adopt failure, head failure, policy failure.
TestWorkspace::assert_that( Outcome::POLICY_BLOCKED === $runner->run( $target, new ConfigurableBranchHost( static fn (): PreparedArchive => $make_archive( $target ), pre_lock: $active_v1, locked: $active_v1, installed: $active_v2, restored: $active_v1, policy_failure: new RuntimeException( 'blocked' ) ) ), 'initial policy failure is POLICY_BLOCKED' );
TestWorkspace::assert_that( Outcome::PROVIDER_FAILED === $runner->run( $target, new ConfigurableBranchHost( static fn (): PreparedArchive => $make_archive( $target ), pre_lock: $active_v1, locked: $active_v1, installed: $active_v2, restored: $active_v1, head_failure: new RuntimeException( 'head moved' ) ) ), 'head verification failure is PROVIDER_FAILED' );
TestWorkspace::assert_that(
	Outcome::INSTALLED_VERSION_MISMATCH === $runner->run(
		$target,
		new ConfigurableBranchHost(
			static fn (): PreparedArchive => $make_archive( $target ),
			pre_lock: $active_v1,
			locked: $active_v1,
			installed: array(
				'identifier' => 'demo/demo.php',
				'version'    => '9.9.9',
				'active'     => true,
			),
			restored: $active_v1,
		)
	),
	'installed version mismatch is INSTALLED_VERSION_MISMATCH'
);
TestWorkspace::assert_that(
	Outcome::ACTIVATION_STATE_CHANGED === $runner->run(
		$target,
		new ConfigurableBranchHost(
			static fn (): PreparedArchive => $make_archive( $target ),
			pre_lock: $active_v1,
			locked: $active_v1,
			installed: array(
				'identifier' => 'demo/demo.php',
				'version'    => '1.2.3',
				'active'     => false,
			),
			restored: $active_v1,
		)
	),
	'update activation drift is ACTIVATION_STATE_CHANGED'
);
$adopt_fail_host = new ConfigurableBranchHost(
	static fn (): PreparedArchive => $make_archive( $install_target ),
	pre_lock: null,
	locked: null,
	installed: array(
		'identifier' => 'demo/demo.php',
		'version'    => '1.2.3',
		'active'     => false,
	),
	restored: $active_v1,
	adopt: false,
);
TestWorkspace::assert_that( Outcome::PERSISTENCE_UNCERTAIN === $runner->run( $install_target, $adopt_fail_host ) && FailureReason::ADOPT_FAILED === $adopt_fail_host->reason, 'install adopt failure is PERSISTENCE_UNCERTAIN with ADOPT_FAILED' );

echo "PASS 1.0 runner sequence, stateless reuse, rollback, maintenance, and postconditions\n";
