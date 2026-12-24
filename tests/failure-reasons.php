<?php
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Standalone process-local variables never enter WordPress runtime; declarations remain checked.
declare(strict_types=1);

require dirname( __DIR__ ) . '/vendor/autoload.php';
require_once __DIR__ . '/Support/WordPressErrorStub.php';

use RAN\WPBranchUpdater\V1\Archive\PreparedArchive;
use RAN\WPBranchUpdater\V1\Contract\BranchHost;
use RAN\WPBranchUpdater\V1\GitHubFixtureProvider;
use RAN\WPBranchUpdater\V1\Runtime\BranchDeploymentRunner;
use RAN\WPBranchUpdater\V1\Runtime\BranchFailure;
use RAN\WPBranchUpdater\V1\Runtime\BranchTarget;
use RAN\WPBranchUpdater\V1\Runtime\FailureReason;
use RAN\WPBranchUpdater\V1\Runtime\Outcome;
use RAN\WPBranchUpdater\V1\WordPress\WordPressCorePackageExecutor;

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Standalone failure-reasons proof shares minimal hook state and host double.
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

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Configurable BranchHost double for failure-reason coverage.
final class RAN_WP_Branch_Updater_ReasonHost implements BranchHost {
	public int $fences              = 0;
	public Outcome|string|null $out = null;
	public ?FailureReason $reason   = null;
	public ?string $detail          = null;
	public bool $cleanup_failed     = false;

	/**
	 * @param Closure(): PreparedArchive $acquire
	 * @param array<string,mixed>        $o
	 */
	public function __construct( private Closure $acquire, private array $o = array() ) {}

	public function acquire_archive(): PreparedArchive {
		if ( isset( $this->o['acquire_failure'] ) && $this->o['acquire_failure'] instanceof Throwable ) {
			throw $this->o['acquire_failure'];
		}
		return ( $this->acquire )();
	}

	public function verify_current_head(): void {}

	public function read_target( string $phase ): ?array {
		if ( array_key_exists( $phase, $this->o ) ) {
			/** @var array{identifier:string,version:string,active:bool}|null $snap */
			$snap = $this->o[ $phase ];
			return $snap;
		}
		if ( 'installed' === $phase ) {
			return array(
				'identifier' => (string) ( $this->o['installed_identifier'] ?? 'demo/demo.php' ),
				'version'    => '1.2.3',
				'active'     => false,
			);
		}
		if ( array_key_exists( 'baseline', $this->o ) ) {
			/** @var array{identifier:string,version:string,active:bool}|null $base */
			$base = $this->o['baseline'];
			return $base;
		}
		return array(
			'identifier' => 'demo/demo.php',
			'version'    => '1.0.0',
			'active'     => false,
		);
	}

	public function assert_mutation_allowed(): void {}

	public function adopt_managed( string $identifier ): bool {
		unset( $identifier );
		return (bool) ( $this->o['adopt'] ?? true );
	}

	public function with_lock( callable $operation ): mixed {
		if ( isset( $this->o['before_lock'] ) && is_callable( $this->o['before_lock'] ) ) {
			( $this->o['before_lock'] )();
		}
		if ( isset( $this->o['lock_failure'] ) && $this->o['lock_failure'] instanceof Throwable ) {
			throw $this->o['lock_failure'];
		}
		return $operation();
	}

	public function record_resolved_ref( string $ref ): void {
		unset( $ref );
	}

	public function mark_mutation_started(): void {
		++$this->fences;
	}

	public function finish( Outcome|string $outcome, ?FailureReason $reason = null, ?string $detail = null, bool $cleanup_failed = false ): void {
		$this->out            = $outcome;
		$this->reason         = $reason;
		$this->detail         = $detail;
		$this->cleanup_failed = $cleanup_failed;
	}
}

$assert = static function ( bool $actual, string $message ): void {
	if ( ! $actual ) {
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- CLI assertion diagnostics are not HTML; preserve the actual failing fixture detail.
		throw new RuntimeException( 'FAIL: ' . $message );
	}
};

$tmp  = realpath( sys_get_temp_dir() );
$root = ( is_string( $tmp ) ? $tmp : sys_get_temp_dir() ) . '/ran-branch-failure-reasons-' . bin2hex( random_bytes( 4 ) );
// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create isolated fixture directories.
mkdir( $root . '/custody', 0700, true );
// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create isolated plugins directory.
mkdir( $root . '/plugins', 0700, true );
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- WordPress defines WP_PLUGIN_DIR.
define( 'WP_PLUGIN_DIR', $root . '/plugins' );

$sequence      = 0;
$make_zip      = static function ( array $entries ) use ( $root, &$sequence ): string {
	$path = sprintf( '%s/fixture-%03d.zip', $root, ++$sequence );
	$zip  = new ZipArchive();
	if ( true !== $zip->open( $path, ZipArchive::CREATE | ZipArchive::OVERWRITE ) ) {
		throw new RuntimeException( 'Cannot create fixture ZIP.' );
	}
	foreach ( $entries as $name => $contents ) {
		if ( str_ends_with( (string) $name, '/' ) ? ! $zip->addEmptyDir( (string) $name ) : ! $zip->addFromString( (string) $name, (string) $contents ) ) {
			throw new RuntimeException( 'Cannot add fixture ZIP entry.' );
		}
	}
	$zip->close();
	return $path;
};
$plugin_source = static fn( string $headers = "Plugin Name: Demo\nVersion: 1.2.3" ): string => "<?php\n/*\n{$headers}\n*/\n";
$style         = static fn( string $headers = "Theme Name: Demo\nVersion: 1.2.3" ): string => "/*\n{$headers}\n*/\n";
$valid_plugin  = $make_zip( array( 'repository/demo/demo.php' => $plugin_source() ) );
$valid_theme   = $make_zip( array( 'repository/demo/style.css' => $style() ) );

$run_scenario = static function ( array $o = array() ) use ( $root, $valid_plugin, $valid_theme ): array {
	$pkg_type  = (string) ( $o['package_type'] ?? 'plugin' );
	$operation = (string) ( $o['operation'] ?? 'update' );
	$subdir    = array_key_exists( 'subdirectory', $o ) ? $o['subdirectory'] : 'demo';
	$id        = 'update' === $operation ? (string) ( $o['declared_identifier'] ?? ( 'theme' === $pkg_type ? 'demo' : 'demo/demo.php' ) ) : null;
	$target    = new BranchTarget( $pkg_type, 'demo', $operation, is_string( $subdir ) ? $subdir : null, $id, $o['expected_identifier'] ?? null, $o['selected_commit'] ?? null, false, (bool) ( $o['allow_parent_vcs_checkout'] ?? false ) );
	$fixture   = (string) ( $o['zip'] ?? ( 'theme' === $pkg_type ? $valid_theme : $valid_plugin ) );
	$limit     = (int) ( $o['limit'] ?? 10485760 );
	$ref       = (string) ( $o['ref'] ?? 'abc123' );
	$acquire   = static function () use ( $fixture, $target, $root, $limit, $ref ): PreparedArchive {
		$provider = new GitHubFixtureProvider( $fixture, $ref );
		try {
			return PreparedArchive::download_and_validate( $provider->resolved_ref(), $provider->acquire(), $target, $root . '/custody', $limit );
		} catch ( BranchFailure $failure ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Re-wraps typed BranchFailure enum/screened detail for host_outcome proof.
			throw BranchFailure::host_outcome( 'archive_integrity_failed', $failure->reason, $failure->detail, $failure );
		}
	};
	if ( ! array_key_exists( 'baseline', $o ) && 'install' === $operation ) {
		$o['baseline'] = null;
	}
	$host     = new RAN_WP_Branch_Updater_ReasonHost( $acquire, $o );
	$core_op  = $o['core_op'] ?? static function ( string $action, string $type, string $archive_path ) use ( $id ): mixed {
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
	$executor = new WordPressCorePackageExecutor( $core_op );
	$target_d = isset( $o['target_directory'] ) && is_string( $o['target_directory'] ) ? $o['target_directory'] : $root . '/plugins/demo';
	$maint_p  = isset( $o['maintenance_path'] ) && is_string( $o['maintenance_path'] )
		? $o['maintenance_path']
		: ( (bool) ( $o['maintenance_active'] ?? false ) ? $root . '/.maintenance-on' : $root . '/.maintenance-off' );
	$runner   = new BranchDeploymentRunner(
		$executor,
		$maint_p,
		static fn (): string => $target_d
	);
	$outcome  = $runner->run( $target, $host );
	return array( $outcome, $host );
};

// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Create active maintenance marker with literal timestamp matching WordPress Core's .maintenance format.
file_put_contents( $root . '/.maintenance-on', '<?php $upgrading = ' . time() . ';' );
// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Create expired maintenance marker (> 600s old) to prove Core 10-minute expiry parity.
file_put_contents( $root . '/.maintenance-expired', '<?php $upgrading = ' . ( time() - 601 ) . ';' );
// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Create malformed maintenance marker to prove fail-closed handling.
file_put_contents( $root . '/.maintenance-malformed', '<?php $upgrading = "invalid";' );
// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Create int64-overflow maintenance marker to prove fail-closed handling.
file_put_contents( $root . '/.maintenance-overflow', '<?php $upgrading = 9999999999999999999;' );
// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Create oversized (>512 byte) expired maintenance marker with trailing whitespace so the >512-byte bound itself is exercised.
file_put_contents( $root . '/.maintenance-oversized', '<?php $upgrading = ' . ( time() - 601 ) . ';' . str_repeat( ' ', 520 ) );
symlink( $root . '/.maintenance-expired', $root . '/.maintenance-symlink' );

// 1. Unconditional working-copy refusal for all 4 VCS markers (file, dir, symlink, dangling) on plugin & theme.
$working_root = $root . '/working-copy';
// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create isolated working-copy target.
mkdir( $working_root . '/demo', 0700, true );
foreach ( array( 'plugin', 'theme' ) as $pkg_type ) {
	foreach ( array( '.git', '.svn', '.hg', '.bzr' ) as $marker ) {
		foreach ( array( 'file', 'directory', 'symlink', 'dangling' ) as $kind ) {
			$marker_path = $working_root . '/demo/' . $marker;
			if ( 'directory' === $kind ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create VCS dir marker.
				mkdir( $marker_path, 0700 );
			} elseif ( 'file' === $kind ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Create VCS file marker.
				file_put_contents( $marker_path, 'marker' );
			} else {
				symlink( 'symlink' === $kind ? __FILE__ : $working_root . '/missing', $marker_path );
			}
			try {
				[$out, $host] = $run_scenario(
					array(
						'package_type'     => $pkg_type,
						'target_directory' => $working_root . '/demo',
					)
				);
				$assert( Outcome::POLICY_BLOCKED === $out && FailureReason::TARGET_IS_WORKING_COPY === $host->reason && 0 === $host->fences, 'unconditional working-copy refusal: ' . $pkg_type . '/' . $marker . '/' . $kind );
			} finally {
				if ( 'directory' === $kind ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove VCS dir marker.
					rmdir( $marker_path );
				} else {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove VCS file/symlink marker.
					unlink( $marker_path );
				}
			}
		}
	}
}
// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove empty working-copy target.
rmdir( $working_root . '/demo' );
// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove empty working-copy root.
rmdir( $working_root );

// 1b. Symlinked target directories are refused unconditionally (even with allow_parent_vcs_checkout: true); symlinked ancestors resolving inside a VCS checkout report PARENT_VCS_CHECKOUT unless opted in.
$symlink_real = $root . '/symlink-real-demo';
// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create real directory target for symlink proof.
mkdir( $symlink_real, 0700, true );
$symlink_target = $root . '/symlink-link-demo';
symlink( $symlink_real, $symlink_target );
try {
	foreach ( array( false, true ) as $allow_parent ) {
		[$sym_out, $sym_host] = $run_scenario(
			array(
				'target_directory'          => $symlink_target,
				'allow_parent_vcs_checkout' => $allow_parent,
			)
		);
		$assert(
			Outcome::POLICY_BLOCKED === $sym_out && FailureReason::TARGET_IS_SYMLINK === $sym_host->reason && 0 === $sym_host->fences,
			'symlinked target refused unconditionally as TARGET_IS_SYMLINK (allow_parent=' . ( $allow_parent ? 'true' : 'false' ) . ')'
		);
	}
} finally {
	// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove target symlink fixture.
	unlink( $symlink_target );
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove real symlink target directory.
	rmdir( $symlink_real );
}

$vcs_parent = $root . '/vcs-parent-repo';
// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create VCS-marked parent directory and nested target.
mkdir( $vcs_parent . '/nested/demo', 0700, true );
// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Create ancestor .git marker.
file_put_contents( $vcs_parent . '/.git', 'gitdir: /tmp/fake' );
$parent_alias = $root . '/alias-parent';
symlink( $vcs_parent . '/nested', $parent_alias );
try {
	[$anc_blocked_out, $anc_blocked_host] = $run_scenario(
		array(
			'target_directory'          => $parent_alias . '/demo',
			'allow_parent_vcs_checkout' => false,
		)
	);
	$assert(
		Outcome::POLICY_BLOCKED === $anc_blocked_out && FailureReason::PARENT_VCS_CHECKOUT === $anc_blocked_host->reason && 0 === $anc_blocked_host->fences,
		'symlinked ancestor resolving inside VCS checkout is refused as PARENT_VCS_CHECKOUT'
	);
	[$anc_allowed_out] = $run_scenario(
		array(
			'target_directory'          => $parent_alias . '/demo',
			'allow_parent_vcs_checkout' => true,
		)
	);
	$assert( Outcome::DEPLOYED === $anc_allowed_out, 'symlinked ancestor inside VCS checkout proceeds when allow_parent_vcs_checkout is true' );
} finally {
	// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove ancestor symlink fixture.
	unlink( $parent_alias );
	// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove ancestor .git marker.
	unlink( $vcs_parent . '/.git' );
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove nested demo directory.
	rmdir( $vcs_parent . '/nested/demo' );
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove nested parent directory.
	rmdir( $vcs_parent . '/nested' );
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove VCS parent root.
	rmdir( $vcs_parent );
}

// 2. Core execution failures & restoration classification (including positive target-absence check for failed fresh installs).
foreach ( array(
	'wp_error copy_failed' => array( static fn (): WP_Error => new WP_Error( 'copy_failed', '/var/www/secret' ), Outcome::UPGRADER_FAILED, FailureReason::CORE_WORDPRESS_FAILED, 'copy_failed' ),
	'refused'              => array( static fn (): bool => false, Outcome::UPGRADER_FAILED, FailureReason::CORE_WORDPRESS_REFUSED, null ),
	'uncertain'            => array( static fn (): null => null, Outcome::RESTORATION_UNCERTAIN, FailureReason::CORE_WORDPRESS_UNCERTAIN, null ),
	'mismatch'             => array( static fn (): bool => true, Outcome::RESTORATION_UNCERTAIN, FailureReason::CORE_OPERATION_MISMATCH, null ),
) as $label => [$core_op, $expected_out, $expected_reason, $expected_detail] ) {
	[$out, $host] = $run_scenario( array( 'core_op' => $core_op ) );
	$assert( $expected_out === $out && $expected_reason === $host->reason && $expected_detail === $host->detail, 'core failure ' . $label );
}

// Fresh install failure with absent target -> UPGRADER_FAILED; with leftover target or missing parent -> RESTORATION_UNCERTAIN.
[$absent_out, $absent_host] = $run_scenario(
	array(
		'operation'        => 'install',
		'target_directory' => $root . '/plugins/demo',
		'core_op'          => static fn (): WP_Error => new WP_Error( 'copy_failed', 'err' ),
	)
);
$assert( Outcome::UPGRADER_FAILED === $absent_out && FailureReason::CORE_WORDPRESS_FAILED === $absent_host->reason, 'failed fresh install with positively absent target is UPGRADER_FAILED' );

// Pre-existing directory before fresh install fails pre-lock as POLICY_BLOCKED; leftover directory created during failed Core install stays RESTORATION_UNCERTAIN.
// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create pre-existing target directory to prove pre-lock POLICY_BLOCKED refusal.
mkdir( $root . '/plugins/demo', 0700, true );
[$existing_out, $existing_host] = $run_scenario(
	array(
		'operation'        => 'install',
		'target_directory' => $root . '/plugins/demo',
	)
);
$assert( Outcome::POLICY_BLOCKED === $existing_out && null === $existing_host->reason && 0 === $existing_host->fences, 'fresh install over pre-existing folder fails pre-lock as POLICY_BLOCKED' );
// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove pre-existing target directory before leftover-after-Core proof.
rmdir( $root . '/plugins/demo' );

[$leftover_out, $leftover_host] = $run_scenario(
	array(
		'operation'        => 'install',
		'target_directory' => $root . '/plugins/demo',
		'core_op'          => static function () use ( $root ): WP_Error {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Simulate Core leaving partial directory behind on failed fresh install.
			mkdir( $root . '/plugins/demo', 0700, true );
			return new WP_Error( 'copy_failed', 'err' );
		},
	)
);
$assert( Outcome::RESTORATION_UNCERTAIN === $leftover_out && FailureReason::CORE_WORDPRESS_FAILED === $leftover_host->reason, 'failed fresh install with leftover target stays RESTORATION_UNCERTAIN' );
// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove leftover directory.
rmdir( $root . '/plugins/demo' );

// Unreadable / changed restored baseline retains core detail.
[$unreadable_out, $unreadable_host] = $run_scenario(
	array(
		'restored' => null,
		'core_op'  => static fn (): WP_Error => new WP_Error( 'copy_failed', 'err' ),
	)
);
$assert( Outcome::RESTORATION_UNCERTAIN === $unreadable_out && FailureReason::BASELINE_UNREADABLE === $unreadable_host->reason && 'copy_failed' === $unreadable_host->detail, 'unreadable baseline retains core detail' );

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
$assert( Outcome::RESTORATION_UNCERTAIN === $changed_out && FailureReason::BASELINE_CHANGED === $changed_host->reason && 'remove_old_failed' === $changed_host->detail, 'changed baseline retains core detail' );

// Maintenance active (fresh, malformed, symlinked), expired (>600s allowed), identifier mismatch, ref mismatch.
[$m_out, $m_host] = $run_scenario( array( 'maintenance_active' => true ) );
$assert( Outcome::DEPLOYMENT_MAINTENANCE_ACTIVE === $m_out && FailureReason::PREFLIGHT_MAINTENANCE_ACTIVE === $m_host->reason, 'fresh maintenance file records PREFLIGHT_MAINTENANCE_ACTIVE' );

[$m_exp_out] = $run_scenario( array( 'maintenance_path' => $root . '/.maintenance-expired' ) );
$assert( Outcome::DEPLOYED === $m_exp_out, 'expired maintenance file (>600s) does not block deployment' );

// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Fail on any PHP 8.5 float-string cast warning during overflow marker checks.
set_error_handler(
	static function ( int $severity, string $message, string $file, int $line ): bool {
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- CLI test diagnostic only.
		throw new ErrorException( $message, 0, $severity, $file, $line );
	}
);
try {
	foreach ( array(
		'malformed' => $root . '/.maintenance-malformed',
		'overflow'  => $root . '/.maintenance-overflow',
		'oversized' => $root . '/.maintenance-oversized',
		'symlinked' => $root . '/.maintenance-symlink',
	) as $maint_label => $maint_file ) {
		[$m_bad_out, $m_bad_host] = $run_scenario( array( 'maintenance_path' => $maint_file ) );
		$assert( Outcome::DEPLOYMENT_MAINTENANCE_ACTIVE === $m_bad_out && FailureReason::PREFLIGHT_MAINTENANCE_ACTIVE === $m_bad_host->reason, $maint_label . ' maintenance file fails closed as PREFLIGHT_MAINTENANCE_ACTIVE' );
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
$assert( Outcome::PERSISTENCE_UNCERTAIN === $id_out && FailureReason::IDENTIFIER_MISMATCH === $id_host->reason, 'installed identifier mismatch records IDENTIFIER_MISMATCH' );

[$ref_out, $ref_host] = $run_scenario( array( 'selected_commit' => str_repeat( 'b', 40 ) ) );
$assert( Outcome::PROVIDER_FAILED === $ref_out && FailureReason::REF_MISMATCH === $ref_host->reason, 'commit mismatch records REF_MISMATCH' );

// 3. Archive validation failure reasons + #2099 version details through runner + BranchHost::finish().
// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Standalone CLI fixture models WordPress $wp_version global.
$GLOBALS['wp_version'] = '6.5';
$raw_not_zip           = $root . '/not-a-zip.bin';
// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Create invalid ZIP bytes.
file_put_contents( $raw_not_zip, 'not a zip' );
foreach ( array(
	'not a zip'                => array( $raw_not_zip, FailureReason::ZIP_INVALID, null, array( 'operation' => 'install' ) ),
	'unsafe path'              => array( $make_zip( array( 'repository/../demo/demo.php' => $plugin_source() ) ), FailureReason::PATH_UNSAFE, 'path_dot_segment', array( 'operation' => 'install' ) ),
	'root vcs marker'          => array(
		$make_zip(
			array(
				'repository/demo/demo.php' => $plugin_source(),
				'repository/.git/config'   => '[core]',
			)
		),
		FailureReason::PATH_UNSAFE,
		'path_root_vcs_marker',
		array( 'operation' => 'install' ),
	),
	'missing subdirectory'     => array( $make_zip( array( 'repository/other/demo.php' => $plugin_source() ) ), FailureReason::SUBDIRECTORY_MISSING, null, array( 'operation' => 'install' ) ),
	'package dir missing'      => array(
		$make_zip( array( 'repository/' => '' ) ),
		FailureReason::PACKAGE_DIR_MISSING,
		null,
		array(
			'operation'    => 'install',
			'subdirectory' => null,
		),
	),
	'plugin got theme'         => array( $make_zip( array( 'repository/demo/style.css' => $style() ) ), FailureReason::PACKAGE_TYPE_MISMATCH, null, array( 'operation' => 'install' ) ),
	'requires newer php'       => array( $make_zip( array( 'repository/demo/demo.php' => $plugin_source( "Plugin Name: Demo\nVersion: 1.2.3\nRequires PHP: 99.0" ) ) ), FailureReason::REQUIRES_NEWER_PHP, '99.0', array( 'operation' => 'install' ) ),
	'requires newer wordpress' => array( $make_zip( array( 'repository/demo/demo.php' => $plugin_source( "Plugin Name: Demo\nVersion: 1.2.3\nRequires at least: 99.1" ) ) ), FailureReason::REQUIRES_NEWER_WP, '99.1', array( 'operation' => 'install' ) ),
	'duplicate template'       => array(
		$make_zip( array( 'repository/demo/style.css' => $style( "Theme Name: Demo\nVersion: 1.2.3\nTemplate: a\nTemplate: b" ) ) ),
		FailureReason::HEADER_UNREADABLE,
		'Template',
		array(
			'operation'    => 'install',
			'package_type' => 'theme',
		),
	),
) as $zip_label => [$zip_path, $expected_reason, $expected_detail, $opts] ) {
	[$z_out, $z_host] = $run_scenario( array_merge( $opts, array( 'zip' => $zip_path ) ) );
	$assert(
		Outcome::ARCHIVE_INTEGRITY_FAILED === $z_out
			&& $expected_reason === $z_host->reason
			&& $expected_detail === $z_host->detail
			&& 0 === $z_host->fences,
		'archive failure reason ' . $zip_label
	);
}

// Cleanup temporary fixture tree.
foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST ) as $entry ) {
	if ( $entry->isDir() ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove fixture directories.
		rmdir( $entry->getPathname() );
	} else {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove fixture files.
		unlink( $entry->getPathname() );
	}
}
// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove fixture root.
rmdir( $root );

echo "PASS 1.0 failure reasons, working-copy refusal, restoration, and archive validation proofs\n";
