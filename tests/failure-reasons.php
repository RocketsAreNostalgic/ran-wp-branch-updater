<?php
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Standalone process-local variables never enter WordPress runtime; declarations remain checked.
/**
 * Standalone failure-reason proofs for working-copy refusal, restoration, maintenance, and archives.
 *
 * Exercises BranchDeploymentRunner failure classification through ConfigurableBranchHost and TestWorkspace.
 */

declare(strict_types=1);

require dirname( __DIR__ ) . '/vendor/autoload.php';
require_once __DIR__ . '/Support/WordPressErrorStub.php';

use RAN\WPBranchUpdater\V1\Archive\PreparedArchive;
use RAN\WPBranchUpdater\V1\GitHubFixtureProvider;
use RAN\WPBranchUpdater\V1\Runtime\BranchDeploymentRunner;
use RAN\WPBranchUpdater\V1\Runtime\BranchFailure;
use RAN\WPBranchUpdater\V1\Runtime\BranchTarget;
use RAN\WPBranchUpdater\V1\Runtime\FailureReason;
use RAN\WPBranchUpdater\V1\Runtime\Outcome;
use RAN\WPBranchUpdater\V1\Tests\Support\ConfigurableBranchHost;
use RAN\WPBranchUpdater\V1\Tests\Support\TestWorkspace;
use RAN\WPBranchUpdater\V1\WordPress\WordPressCorePackageExecutor;

final class RAN_WP_Branch_Updater_ReasonHooks {
	/** @var array<string,callable> */
	public static array $filters = array();
	/** @var array<string,callable> */
	public static array $actions = array();
}

// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound, Generic.CodeAnalysis.UnusedFunctionParameter.Found, Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- WordPress hook stubs.
function add_filter( string $hook_name, callable $callback, int $priority = 10, int $accepted_args = 1 ): bool {
	RAN_WP_Branch_Updater_ReasonHooks::$filters[ $hook_name ] = $callback;
	return true;
}
// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound, Generic.CodeAnalysis.UnusedFunctionParameter.Found, Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- WordPress hook stubs.
function remove_filter( string $hook_name, callable $callback, int $priority = 10 ): bool {
	unset( RAN_WP_Branch_Updater_ReasonHooks::$filters[ $hook_name ] );
	return true;
}
// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound, Generic.CodeAnalysis.UnusedFunctionParameter.Found, Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- WordPress hook stubs.
function add_action( string $hook_name, callable $callback, int $priority = 10, int $accepted_args = 1 ): bool {
	RAN_WP_Branch_Updater_ReasonHooks::$actions[ $hook_name ] = $callback;
	return true;
}
// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound, Generic.CodeAnalysis.UnusedFunctionParameter.Found, Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- WordPress hook stubs.
function remove_action( string $hook_name, callable $callback, int $priority = 10 ): bool {
	unset( RAN_WP_Branch_Updater_ReasonHooks::$actions[ $hook_name ] );
	return true;
}
/** @param callable|string|array<int,mixed>|false $callback */
// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound, Generic.CodeAnalysis.UnusedFunctionParameter.Found, Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- WordPress hook stubs.
function has_action( string $hook_name, callable|string|array|false $callback = false ): int|false {
	return isset( RAN_WP_Branch_Updater_ReasonHooks::$actions[ $hook_name ] ) ? 10 : false;
}

$workspace   = TestWorkspace::create( 'ran-branch-failure-reasons' );
$custody     = $workspace->make_dir( 'custody' );
$plugins_dir = $workspace->make_dir( 'plugins' );
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- WordPress defines WP_PLUGIN_DIR.
define( 'WP_PLUGIN_DIR', $plugins_dir );

$plugin_source = static fn( string $headers = "Plugin Name: Demo\nVersion: 1.2.3" ): string => "<?php\n/*\n{$headers}\n*/\n";
$style         = static fn( string $headers = "Theme Name: Demo\nVersion: 1.2.3" ): string => "/*\n{$headers}\n*/\n";
$valid_plugin  = $workspace->make_zip( array( 'repository/demo/demo.php' => $plugin_source() ) );
$valid_theme   = $workspace->make_zip( array( 'repository/demo/style.css' => $style() ) );

$run_scenario = static function ( array $o = array() ) use ( $workspace, $custody, $plugins_dir, $valid_plugin, $valid_theme ): array {
	$pkg_type  = (string) ( $o['package_type'] ?? 'plugin' );
	$operation = (string) ( $o['operation'] ?? 'update' );
	$subdir    = array_key_exists( 'subdirectory', $o ) ? $o['subdirectory'] : 'demo';
	$id        = 'update' === $operation ? (string) ( $o['declared_identifier'] ?? ( 'theme' === $pkg_type ? 'demo' : 'demo/demo.php' ) ) : null;
	$target    = new BranchTarget( $pkg_type, 'demo', $operation, is_string( $subdir ) ? $subdir : null, $id, $o['expected_identifier'] ?? null, $o['selected_commit'] ?? null, false, (bool) ( $o['allow_parent_vcs_checkout'] ?? false ) );
	$fixture   = (string) ( $o['zip'] ?? ( 'theme' === $pkg_type ? $valid_theme : $valid_plugin ) );
	$limit     = (int) ( $o['limit'] ?? 10485760 );
	$ref       = (string) ( $o['ref'] ?? 'abc123' );
	$acquire   = static function () use ( $fixture, $target, $custody, $limit, $ref ): PreparedArchive {
		$provider = new GitHubFixtureProvider( $fixture, $ref );
		try {
			return PreparedArchive::download_and_validate( $provider->resolved_ref(), $provider->acquire(), $target, $custody, $limit );
		} catch ( BranchFailure $failure ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Re-wraps typed BranchFailure enum/screened detail for host_outcome proof.
			throw BranchFailure::host_outcome( 'archive_integrity_failed', $failure->reason, $failure->detail, $failure );
		}
	};
	$baseline  = array_key_exists( 'baseline', $o )
		? $o['baseline']
		: ( 'install' === $operation ? null : array(
			'identifier' => 'demo/demo.php',
			'version'    => '1.0.0',
			'active'     => false,
		) );
	$installed = array_key_exists( 'installed', $o )
		? $o['installed']
		: array(
			'identifier' => (string) ( $o['installed_identifier'] ?? 'demo/demo.php' ),
			'version'    => '1.2.3',
			'active'     => false,
		);
	$host      = new ConfigurableBranchHost(
		$acquire,
		pre_lock: array_key_exists( 'pre_lock', $o ) ? $o['pre_lock'] : $baseline,
		locked: array_key_exists( 'locked', $o ) ? $o['locked'] : $baseline,
		installed: $installed,
		restored: array_key_exists( 'restored', $o ) ? $o['restored'] : $baseline,
		adopt: (bool) ( $o['adopt'] ?? true ),
		acquire_failure: isset( $o['acquire_failure'] ) && $o['acquire_failure'] instanceof Throwable ? $o['acquire_failure'] : null,
		lock_failure: isset( $o['lock_failure'] ) && $o['lock_failure'] instanceof Throwable ? $o['lock_failure'] : null,
	);
	$core_op   = $o['core_op'] ?? static function ( string $action, string $type, string $archive_path ) use ( $id ): mixed {
		$extra = array(
			'type'   => $type,
			'action' => $action,
		);
		if ( null !== $id ) {
			$extra[ $type ] = $id;
		}
		$pre = RAN_WP_Branch_Updater_ReasonHooks::$filters['upgrader_pre_download'] ?? null;
		if ( is_callable( $pre ) ) {
			$pre( false, $archive_path, null, $extra );
		}
		$complete = RAN_WP_Branch_Updater_ReasonHooks::$actions['upgrader_process_complete'] ?? null;
		if ( is_callable( $complete ) ) {
			$complete( new stdClass(), $extra );
		}
		return true;
	};
	$executor  = new WordPressCorePackageExecutor( $core_op );
	$target_d  = isset( $o['target_directory'] ) && is_string( $o['target_directory'] ) ? $o['target_directory'] : $plugins_dir . '/demo';
	$maint_p   = isset( $o['maintenance_path'] ) && is_string( $o['maintenance_path'] )
		? $o['maintenance_path']
		: ( (bool) ( $o['maintenance_active'] ?? false ) ? $workspace->path( '.maintenance-on' ) : $workspace->path( '.maintenance-off' ) );
	$runner    = new BranchDeploymentRunner(
		$executor,
		$maint_p,
		static fn (): string => $target_d
	);
	$outcome   = $runner->run( $target, $host );
	return array( $outcome, $host );
};

$workspace->write_file( '.maintenance-on', '<?php $upgrading = ' . time() . ';' );
$maint_expired = $workspace->write_file( '.maintenance-expired', '<?php $upgrading = ' . ( time() - 601 ) . ';' );
$workspace->write_file( '.maintenance-malformed', '<?php $upgrading = "invalid";' );
$workspace->write_file( '.maintenance-overflow', '<?php $upgrading = 9999999999999999999;' );
$workspace->write_file( '.maintenance-oversized', '<?php $upgrading = ' . ( time() - 601 ) . ';' . str_repeat( ' ', 520 ) );
symlink( $maint_expired, $workspace->path( '.maintenance-symlink' ) );

// 1. Unconditional working-copy refusal for all 4 VCS markers (file, dir, symlink, dangling) on plugin & theme.
$working_root = $workspace->make_dir( 'working-copy' );
$working_demo = $workspace->make_dir( 'working-copy/demo' );
foreach ( array( 'plugin', 'theme' ) as $pkg_type ) {
	foreach ( array( '.git', '.svn', '.hg', '.bzr' ) as $marker ) {
		foreach ( array( 'file', 'directory', 'symlink', 'dangling' ) as $kind ) {
			$marker_path = $working_demo . '/' . $marker;
			if ( 'directory' === $kind ) {
				$workspace->make_dir( 'working-copy/demo/' . $marker );
			} elseif ( 'file' === $kind ) {
				$workspace->write_file( 'working-copy/demo/' . $marker, 'marker' );
			} else {
				symlink( 'symlink' === $kind ? __FILE__ : $working_root . '/missing', $marker_path );
			}
			try {
				[$out, $host] = $run_scenario(
					array(
						'package_type'     => $pkg_type,
						'target_directory' => $working_demo,
					)
				);
				TestWorkspace::assert_that( Outcome::POLICY_BLOCKED === $out && FailureReason::TARGET_IS_WORKING_COPY === $host->reason && 0 === $host->fence_calls, 'unconditional working-copy refusal: ' . $pkg_type . '/' . $marker . '/' . $kind );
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
TestWorkspace::remove_tree( $working_root );

// 1b. Symlinked target directories are refused unconditionally (even with allow_parent_vcs_checkout: true); symlinked ancestors resolving inside a VCS checkout report PARENT_VCS_CHECKOUT unless opted in.
$symlink_real   = $workspace->make_dir( 'symlink-real-demo' );
$symlink_target = $workspace->path( 'symlink-link-demo' );
symlink( $symlink_real, $symlink_target );
foreach ( array( false, true ) as $allow_parent ) {
	[$sym_out, $sym_host] = $run_scenario(
		array(
			'target_directory'          => $symlink_target,
			'allow_parent_vcs_checkout' => $allow_parent,
		)
	);
	TestWorkspace::assert_that(
		Outcome::POLICY_BLOCKED === $sym_out && FailureReason::TARGET_IS_SYMLINK === $sym_host->reason && 0 === $sym_host->fence_calls,
		'symlinked target refused unconditionally as TARGET_IS_SYMLINK (allow_parent=' . ( $allow_parent ? 'true' : 'false' ) . ')'
	);
}

$vcs_parent   = $workspace->make_dir( 'vcs-parent-repo/nested/demo' );
$parent_alias = $workspace->path( 'alias-parent' );
$workspace->write_file( 'vcs-parent-repo/.git', 'gitdir: /tmp/fake' );
symlink( dirname( $vcs_parent ), $parent_alias );
[$anc_blocked_out, $anc_blocked_host] = $run_scenario(
	array(
		'target_directory'          => $parent_alias . '/demo',
		'allow_parent_vcs_checkout' => false,
	)
);
TestWorkspace::assert_that(
	Outcome::POLICY_BLOCKED === $anc_blocked_out && FailureReason::PARENT_VCS_CHECKOUT === $anc_blocked_host->reason && 0 === $anc_blocked_host->fence_calls,
	'symlinked ancestor resolving inside VCS checkout is refused as PARENT_VCS_CHECKOUT'
);
[$anc_allowed_out] = $run_scenario(
	array(
		'target_directory'          => $parent_alias . '/demo',
		'allow_parent_vcs_checkout' => true,
	)
);
TestWorkspace::assert_that( Outcome::DEPLOYED === $anc_allowed_out, 'symlinked ancestor inside VCS checkout proceeds when allow_parent_vcs_checkout is true' );

// 2. Core execution failures & restoration classification (including positive target-absence check for failed fresh installs).
foreach ( array(
	'wp_error copy_failed' => array( static fn (): WP_Error => new WP_Error( 'copy_failed', '/var/www/secret' ), Outcome::UPGRADER_FAILED, FailureReason::CORE_WORDPRESS_FAILED, 'copy_failed' ),
	'refused'              => array( static fn (): bool => false, Outcome::UPGRADER_FAILED, FailureReason::CORE_WORDPRESS_REFUSED, null ),
	'uncertain'            => array( static fn (): null => null, Outcome::RESTORATION_UNCERTAIN, FailureReason::CORE_WORDPRESS_UNCERTAIN, null ),
	'mismatch'             => array( static fn (): bool => true, Outcome::RESTORATION_UNCERTAIN, FailureReason::CORE_OPERATION_MISMATCH, null ),
) as $label => [$core_op, $expected_out, $expected_reason, $expected_detail] ) {
	[$out, $host] = $run_scenario( array( 'core_op' => $core_op ) );
	TestWorkspace::assert_that( $expected_out === $out && $expected_reason === $host->reason && $expected_detail === $host->detail, 'core failure ' . $label );
}

// Fresh install failure with absent target -> UPGRADER_FAILED; with leftover target or missing parent -> RESTORATION_UNCERTAIN.
[$absent_out, $absent_host] = $run_scenario(
	array(
		'operation'        => 'install',
		'target_directory' => $plugins_dir . '/demo',
		'core_op'          => static fn (): WP_Error => new WP_Error( 'copy_failed', 'err' ),
	)
);
TestWorkspace::assert_that( Outcome::UPGRADER_FAILED === $absent_out && FailureReason::CORE_WORDPRESS_FAILED === $absent_host->reason, 'failed fresh install with positively absent target is UPGRADER_FAILED' );

// Pre-existing directory before fresh install fails pre-lock as POLICY_BLOCKED; leftover directory created during failed Core install stays RESTORATION_UNCERTAIN.
$workspace->make_dir( 'plugins/demo' );
[$existing_out, $existing_host] = $run_scenario(
	array(
		'operation'        => 'install',
		'target_directory' => $plugins_dir . '/demo',
	)
);
TestWorkspace::assert_that( Outcome::POLICY_BLOCKED === $existing_out && null === $existing_host->reason && 0 === $existing_host->fence_calls, 'fresh install over pre-existing folder fails pre-lock as POLICY_BLOCKED' );
TestWorkspace::remove_tree( $plugins_dir . '/demo' );

[$leftover_out, $leftover_host] = $run_scenario(
	array(
		'operation'        => 'install',
		'target_directory' => $plugins_dir . '/demo',
		'core_op'          => static function () use ( $workspace ): WP_Error {
			$workspace->make_dir( 'plugins/demo' );
			return new WP_Error( 'copy_failed', 'err' );
		},
	)
);
TestWorkspace::assert_that( Outcome::RESTORATION_UNCERTAIN === $leftover_out && FailureReason::CORE_WORDPRESS_FAILED === $leftover_host->reason, 'failed fresh install with leftover target stays RESTORATION_UNCERTAIN' );
TestWorkspace::remove_tree( $plugins_dir . '/demo' );

// Unreadable / changed restored baseline retains core detail.
[$unreadable_out, $unreadable_host] = $run_scenario(
	array(
		'restored' => null,
		'core_op'  => static fn (): WP_Error => new WP_Error( 'copy_failed', 'err' ),
	)
);
TestWorkspace::assert_that( Outcome::RESTORATION_UNCERTAIN === $unreadable_out && FailureReason::BASELINE_UNREADABLE === $unreadable_host->reason && 'copy_failed' === $unreadable_host->detail, 'unreadable baseline retains core detail' );

[$changed_out, $changed_host] = $run_scenario(
	array(
		'restored' => array(
			'identifier' => 'demo/demo.php',
			'version'    => '9.9.9',
			'active'     => false,
		),
		'core_op'  => static fn (): WP_Error => new WP_Error( 'remove_old_failed', 'err' ),
	)
);
TestWorkspace::assert_that( Outcome::RESTORATION_UNCERTAIN === $changed_out && FailureReason::BASELINE_CHANGED === $changed_host->reason && 'remove_old_failed' === $changed_host->detail, 'changed baseline retains core detail' );

// Maintenance active (fresh, malformed, symlinked), expired (>600s allowed), identifier mismatch, ref mismatch.
[$m_out, $m_host] = $run_scenario( array( 'maintenance_active' => true ) );
TestWorkspace::assert_that( Outcome::DEPLOYMENT_MAINTENANCE_ACTIVE === $m_out && FailureReason::PREFLIGHT_MAINTENANCE_ACTIVE === $m_host->reason, 'fresh maintenance file records PREFLIGHT_MAINTENANCE_ACTIVE' );

[$m_exp_out] = $run_scenario( array( 'maintenance_path' => $maint_expired ) );
TestWorkspace::assert_that( Outcome::DEPLOYED === $m_exp_out, 'expired maintenance file (>600s) does not block deployment' );

// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Fail on any PHP 8.5 float-string cast warning during overflow marker checks.
set_error_handler(
	static function ( int $severity, string $message, string $file, int $line ): bool {
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- CLI test diagnostic only.
		throw new ErrorException( $message, 0, $severity, $file, $line );
	}
);
try {
	foreach ( array(
		'malformed' => $workspace->path( '.maintenance-malformed' ),
		'overflow'  => $workspace->path( '.maintenance-overflow' ),
		'oversized' => $workspace->path( '.maintenance-oversized' ),
		'symlinked' => $workspace->path( '.maintenance-symlink' ),
	) as $maint_label => $maint_file ) {
		[$m_bad_out, $m_bad_host] = $run_scenario( array( 'maintenance_path' => $maint_file ) );
		TestWorkspace::assert_that( Outcome::DEPLOYMENT_MAINTENANCE_ACTIVE === $m_bad_out && FailureReason::PREFLIGHT_MAINTENANCE_ACTIVE === $m_bad_host->reason, $maint_label . ' maintenance file fails closed as PREFLIGHT_MAINTENANCE_ACTIVE' );
	}
} finally {
	restore_error_handler();
}

[$id_out, $id_host] = $run_scenario(
	array(
		'operation'            => 'install',
		'expected_identifier'  => 'demo/demo.php',
		'installed_identifier' => 'demo/other.php',
	)
);
TestWorkspace::assert_that( Outcome::PERSISTENCE_UNCERTAIN === $id_out && FailureReason::IDENTIFIER_MISMATCH === $id_host->reason, 'installed identifier mismatch records IDENTIFIER_MISMATCH' );

[$ref_out, $ref_host] = $run_scenario( array( 'selected_commit' => str_repeat( 'b', 40 ) ) );
TestWorkspace::assert_that( Outcome::PROVIDER_FAILED === $ref_out && FailureReason::REF_MISMATCH === $ref_host->reason, 'commit mismatch records REF_MISMATCH' );

// 3. Archive validation failure reasons + #2099 version details through runner + BranchHost::finish().
// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Standalone CLI fixture models WordPress $wp_version global.
$GLOBALS['wp_version'] = '6.5';
$raw_not_zip           = $workspace->write_file( 'not-a-zip.bin', 'not a zip' );
foreach ( array(
	'not a zip'                => array( $raw_not_zip, FailureReason::ZIP_INVALID, null, array( 'operation' => 'install' ) ),
	'unsafe path'              => array( $workspace->make_zip( array( 'repository/../demo/demo.php' => $plugin_source() ) ), FailureReason::PATH_UNSAFE, 'path_dot_segment', array( 'operation' => 'install' ) ),
	'root vcs marker'          => array(
		$workspace->make_zip(
			array(
				'repository/demo/demo.php' => $plugin_source(),
				'repository/.git/config'   => '[core]',
			)
		),
		FailureReason::PATH_UNSAFE,
		'path_root_vcs_marker',
		array( 'operation' => 'install' ),
	),
	'missing subdirectory'     => array( $workspace->make_zip( array( 'repository/other/demo.php' => $plugin_source() ) ), FailureReason::SUBDIRECTORY_MISSING, null, array( 'operation' => 'install' ) ),
	'package dir missing'      => array(
		$workspace->make_zip( array( 'repository/' => null ) ),
		FailureReason::PACKAGE_DIR_MISSING,
		null,
		array(
			'operation'    => 'install',
			'subdirectory' => null,
		),
	),
	'plugin got theme'         => array( $workspace->make_zip( array( 'repository/demo/style.css' => $style() ) ), FailureReason::PACKAGE_TYPE_MISMATCH, null, array( 'operation' => 'install' ) ),
	'requires newer php'       => array( $workspace->make_zip( array( 'repository/demo/demo.php' => $plugin_source( "Plugin Name: Demo\nVersion: 1.2.3\nRequires PHP: 99.0" ) ) ), FailureReason::REQUIRES_NEWER_PHP, '99.0', array( 'operation' => 'install' ) ),
	'requires newer wordpress' => array( $workspace->make_zip( array( 'repository/demo/demo.php' => $plugin_source( "Plugin Name: Demo\nVersion: 1.2.3\nRequires at least: 99.1" ) ) ), FailureReason::REQUIRES_NEWER_WP, '99.1', array( 'operation' => 'install' ) ),
	'duplicate template'       => array(
		$workspace->make_zip( array( 'repository/demo/style.css' => $style( "Theme Name: Demo\nVersion: 1.2.3\nTemplate: a\nTemplate: b" ) ) ),
		FailureReason::HEADER_UNREADABLE,
		'Template',
		array(
			'operation'    => 'install',
			'package_type' => 'theme',
		),
	),
) as $zip_label => [$zip_path, $expected_reason, $expected_detail, $opts] ) {
	[$z_out, $z_host] = $run_scenario( array_merge( $opts, array( 'zip' => $zip_path ) ) );
	TestWorkspace::assert_that(
		Outcome::ARCHIVE_INTEGRITY_FAILED === $z_out
			&& $expected_reason === $z_host->reason
			&& $expected_detail === $z_host->detail
			&& 0 === $z_host->fence_calls,
		'archive failure reason ' . $zip_label
	);
}

echo "PASS 1.0 failure reasons, working-copy refusal, restoration, and archive validation proofs\n";
