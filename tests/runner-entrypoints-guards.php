<?php
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Standalone process-local variables never enter WordPress runtime; declarations remain checked.
declare(strict_types=1);

require dirname( __DIR__ ) . '/vendor/autoload.php';
require_once __DIR__ . '/Support/WordPressErrorStub.php';
require_once __DIR__ . '/Support/WordPressThemeStub.php';

use RAN\WPBranchUpdater\V1\Archive\PreparedArchive;
use RAN\WPBranchUpdater\V1\Runtime\BranchDeploymentOptions;
use RAN\WPBranchUpdater\V1\Runtime\BranchDeploymentRunner;
use RAN\WPBranchUpdater\V1\Runtime\BranchFailure;
use RAN\WPBranchUpdater\V1\Runtime\BranchTarget;
use RAN\WPBranchUpdater\V1\Runtime\FailureReason;
use RAN\WPBranchUpdater\V1\Runtime\Outcome;
use RAN\WPBranchUpdater\V1\WordPress\WordPressCorePackageExecutor;
use RAN\WPBranchUpdater\V1\WordPress\WordPressUpdaterLock;

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Standalone entrypoint guards state holder.
final class RAN_WP_Branch_Updater_GuardState {
	/** @var array<string,callable> */
	public static array $filters = array();
	/** @var array<string,array<int,list<callable>>> */
	public static array $actions = array();
	/** @var array<string,array<string,string>> */
	public static array $disk_plugins = array();
	/** @var array<string,string> */
	public static array $disk_themes = array();
	public static string $theme_root = '';
	public static string $temp_dir   = '';
	public static string $probe_dir  = '';
	public static string $probe_file = '';
	public static int $executes      = 0;

	public static function reset( string $theme_root, string $temp_dir ): void {
		self::$filters      = array();
		self::$actions      = array();
		self::$disk_plugins = array();
		self::$disk_themes  = array();
		WP_Theme::$themes   = array();
		self::$theme_root   = $theme_root;
		self::$temp_dir     = $temp_dir;
		self::$executes     = 0;
	}

	public static function run_action_hook( string $hook_name ): void {
		$priorities = array_keys( self::$actions[ $hook_name ] ?? array() );
		sort( $priorities );
		foreach ( $priorities as $priority ) {
			foreach ( self::$actions[ $hook_name ][ $priority ] ?? array() as $callback ) {
				$callback();
			}
		}
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Lock double for entrypoint guards proof.
final class RAN_WP_Branch_Updater_GuardLock extends WordPressUpdaterLock {
	public int $calls = 0;
	/** @param (Closure(): void)|null $on_lock */
	public function __construct( private ?Throwable $failure = null, private ?Closure $on_lock = null ) {}
	public function run( callable $operation ): mixed {
		++$this->calls;
		if ( null !== $this->on_lock ) {
			( $this->on_lock )();
		}
		if ( null !== $this->failure ) {
			throw $this->failure;
		}
		return $operation();
	}
}

// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound, Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- WordPress hook stubs.
function add_filter( string $hook_name, callable $callback, int $priority = 10, int $accepted_args = 1 ): bool {
	RAN_WP_Branch_Updater_GuardState::$filters[ $hook_name ] = $callback;
	return true;
}
// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound, Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- WordPress hook stubs.
function remove_filter( string $hook_name, callable $callback, int $priority = 10 ): bool {
	unset( RAN_WP_Branch_Updater_GuardState::$filters[ $hook_name ] );
	return true;
}
// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound, Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- WordPress hook stubs.
function add_action( string $hook_name, callable $callback, int $priority = 10, int $accepted_args = 1 ): bool {
	RAN_WP_Branch_Updater_GuardState::$actions[ $hook_name ][ $priority ][] = $callback;
	return true;
}
// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound, Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- WordPress hook stubs.
function remove_action( string $hook_name, callable $callback, int $priority = 10 ): bool {
	if ( isset( RAN_WP_Branch_Updater_GuardState::$actions[ $hook_name ][ $priority ] ) ) {
		RAN_WP_Branch_Updater_GuardState::$actions[ $hook_name ][ $priority ] = array_values(
			array_filter(
				RAN_WP_Branch_Updater_GuardState::$actions[ $hook_name ][ $priority ],
				static fn ( callable $entry ): bool => $entry !== $callback
			)
		);
	}
	return true;
}
/** @param callable|string|array<int,mixed>|false $callback */
// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound, Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- WordPress hook stubs.
function has_action( string $hook_name, callable|string|array|false $callback = false ): int|false {
	foreach ( RAN_WP_Branch_Updater_GuardState::$actions[ $hook_name ] ?? array() as $priority => $entries ) {
		if ( false === $callback ) {
			return array() !== $entries ? $priority : false;
		}
		foreach ( $entries as $entry ) {
			if ( $entry === $callback ) {
				return $priority;
			}
		}
	}
	return false;
}
// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress temp-dir stub.
function get_temp_dir(): string {
	return RAN_WP_Branch_Updater_GuardState::$temp_dir;
}
// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress filesystem stub.
function get_filesystem_method(): string {
	return 'direct';
}
/** @return array<string,array<string,string>> */
// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound, Generic.CodeAnalysis.UnusedFunctionParameter.Found -- WordPress plugin registry stub.
function get_plugins( string $plugin_folder = '' ): array {
	return RAN_WP_Branch_Updater_GuardState::$disk_plugins;
}
// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound, Generic.CodeAnalysis.UnusedFunctionParameter.Found -- WordPress active-plugin stub.
function is_plugin_active( string $plugin ): bool {
	return false;
}
// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound, Generic.CodeAnalysis.UnusedFunctionParameter.Found -- WordPress plugin cache stub.
function wp_clean_plugins_cache( bool $clear_update_cache = true ): void {}
// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress theme stubs.
function wp_get_theme( string $stylesheet = '' ): WP_Theme {
	return new WP_Theme( $stylesheet );
}
// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress theme stubs.
function get_stylesheet(): string {
	return 'default-theme';
}
// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress theme stubs.
function get_template(): string {
	return 'default-theme';
}
// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound, Generic.CodeAnalysis.UnusedFunctionParameter.Found -- WordPress theme root stub.
function get_theme_root( string $stylesheet_or_template = '' ): string {
	return RAN_WP_Branch_Updater_GuardState::$theme_root;
}
// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress theme cache stub.
function wp_clean_themes_cache( bool $clear_update_cache = true ): void {
	if ( ! $clear_update_cache ) {
		WP_Theme::$themes = RAN_WP_Branch_Updater_GuardState::$disk_themes;
	}
}

$assert = static function ( bool $actual, string $message ): void {
	if ( ! $actual ) {
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- CLI assertion diagnostics are not HTML.
		throw new RuntimeException( 'FAIL: ' . $message );
	}
};

$tmp  = realpath( sys_get_temp_dir() );
$root = ( is_string( $tmp ) ? $tmp : sys_get_temp_dir() ) . '/ran-branch-entrypoints-guards-' . bin2hex( random_bytes( 4 ) );
foreach ( array( '/tmp', '/explicit', '/plugins', '/themes' ) as $dir ) {
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create isolated fixture directories.
	mkdir( $root . $dir, 0700, true );
}
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- WordPress defines WP_PLUGIN_DIR.
define( 'WP_PLUGIN_DIR', $root . '/plugins' );
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- WordPress defines WP_CONTENT_DIR.
define( 'WP_CONTENT_DIR', $root );

$make_zip       = static function ( string $name, string $entry, string $contents ) use ( $root ): string {
	$path = $root . '/' . $name . '.zip';
	$zip  = new ZipArchive();
	$zip->open( $path, ZipArchive::CREATE | ZipArchive::OVERWRITE );
	$zip->addFromString( $entry, $contents );
	$zip->close();
	return $path;
};
$copy_zip       = static function ( string $source, ?string &$seen_dest = null, ?Closure $extra = null ): Closure {
	return static function ( string $dest, int $max ) use ( $source, &$seen_dest, $extra ): void {
		unset( $max );
		$seen_dest = $dest;
		copy( $source, $dest );
		if ( null !== $extra ) {
			$extra( $dest );
		}
	};
};
$throws_invalid = static function ( callable $callback, string $label ) use ( $assert ): void {
	$thrown = false;
	try {
		$callback();
	} catch ( InvalidArgumentException ) {
		$thrown = true;
	}
	$assert( $thrown, 'expected InvalidArgumentException: ' . $label );
};

try {
	$plugin_zip = $make_zip( 'plugin', 'repository/demo/demo.php', "<?php\n/*\nPlugin Name: Demo\nVersion: 1.0.0\n*/\n" );
	$runner     = new BranchDeploymentRunner(
		new WordPressCorePackageExecutor(
			static function ( string $action, string $type, string $archive_path, ?object $offer ): mixed {
				unset( $offer );
				++RAN_WP_Branch_Updater_GuardState::$executes;
				$extra = array(
					'type'   => $type,
					'action' => $action,
				);
				if ( is_callable( RAN_WP_Branch_Updater_GuardState::$filters['upgrader_pre_download'] ?? null ) ) {
					( RAN_WP_Branch_Updater_GuardState::$filters['upgrader_pre_download'] )( false, $archive_path, null, $extra );
				}
				RAN_WP_Branch_Updater_GuardState::$disk_plugins['demo/demo.php'] = array( 'Version' => '1.0.0' );
				foreach ( RAN_WP_Branch_Updater_GuardState::$actions['upgrader_process_complete'] ?? array() as $callbacks ) {
					foreach ( $callbacks as $callback ) {
						$callback( new stdClass(), $extra );
					}
				}
				return true;
			}
		),
		$root . '/.maintenance'
	);

	$cli_args = is_array( $argv ?? null ) ? $argv : array();
	if ( isset( $cli_args[1] ) && '--fatal-owned-staging-probe' === $cli_args[1] && is_string( $cli_args[2] ?? null ) ) {
		$report_path = $cli_args[2];
		RAN_WP_Branch_Updater_GuardState::reset( $root . '/themes', $root . '/tmp' );
		RAN_WP_Branch_Updater_GuardState::$probe_dir  = '';
		RAN_WP_Branch_Updater_GuardState::$probe_file = '';
		register_shutdown_function(
			static function () use ( $report_path, $root ): void {
				RAN_WP_Branch_Updater_GuardState::run_action_hook( 'shutdown' );
				$owned_dir = RAN_WP_Branch_Updater_GuardState::$probe_dir;
				$seen_file = RAN_WP_Branch_Updater_GuardState::$probe_file;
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
				if ( is_dir( $root ) ) {
					foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST ) as $entry ) {
						// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir, WordPress.WP.AlternativeFunctions.unlink_unlink -- Clean isolated child fixture tree.
						( $entry->isLink() || ! $entry->isDir() ) ? unlink( $entry->getPathname() ) : rmdir( $entry->getPathname() );
					}
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Clean isolated child fixture root.
					rmdir( $root );
				}
			}
		);
		$fatal_runner = new BranchDeploymentRunner(
			new WordPressCorePackageExecutor(
				static function ( string $action, string $type, string $archive_path ): mixed {
					unset( $action, $type );
					RAN_WP_Branch_Updater_GuardState::$probe_file = $archive_path;
					RAN_WP_Branch_Updater_GuardState::$probe_dir  = dirname( $archive_path );
					exit( 1 );
				}
			),
			$root . '/.maintenance'
		);
		$fatal_runner->deploy_plugin( 'demo', 'ref-fatal-dir', $copy_zip( $plugin_zip ), new BranchDeploymentOptions( operation: 'install', subdirectory: 'demo', lock: new RAN_WP_Branch_Updater_GuardLock() ) );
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
		RAN_WP_Branch_Updater_GuardState::reset( $root . '/themes', $root . '/tmp' );
		if ( in_array( $case, array( 'folder', 'case_alias', 'vcs' ), true ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create pre-existing non-package, VCS, or case-colliding folder.
			mkdir( $target_path, 0700, true );
			if ( 'vcs' === $case ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Create .git marker to verify TARGET_IS_WORKING_COPY preservation.
				file_put_contents( $target_path . '/.git', 'gitdir: /tmp/fake' );
			}
		} elseif ( 'dangling' === $case ) {
			symlink( $root . '/missing-target', $target_path );
		} elseif ( 'symlink_dir' === $case ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create live target directory behind symlink.
			mkdir( $root . '/symlink-real-' . $slug, 0700, true );
			symlink( $root . '/symlink-real-' . $slug, $target_path );
		} elseif ( 'plugin' === $pkg_type ) {
			RAN_WP_Branch_Updater_GuardState::$disk_plugins['demo/demo.php'] = array( 'Version' => '1.0.0' );
		} else {
			RAN_WP_Branch_Updater_GuardState::$disk_themes['alt'] = '1.0.0';
		}
		$dl   = false;
		$lock = new RAN_WP_Branch_Updater_GuardLock();
		$cb   = static function () use ( &$dl ): void {
			$dl = true;
		};
		$opts = new BranchDeploymentOptions( operation: 'install', subdirectory: $slug, lock: $lock );
		$res  = 'plugin' === $pkg_type ? $runner->deploy_plugin( $slug, 'ref-1', $cb, $opts ) : $runner->deploy_theme( $slug, 'ref-1', $cb, $opts );
		$assert( Outcome::POLICY_BLOCKED === $res['outcome'] && $expected_reason === $res['reason'] && ! $res['cleanup_failed'] && ! $dl && 0 === $lock->calls && 0 === RAN_WP_Branch_Updater_GuardState::$executes && array() === glob( $root . '/tmp/ran-branch-updater-*' ), $pkg_type . ' install pre-lock refused (' . $case . ')' );
		if ( 'vcs' === $case ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Clean .git marker.
			unlink( $target_path . '/.git' );
		}
		if ( in_array( $case, array( 'folder', 'case_alias', 'vcs' ), true ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Clean pre-existing folder.
			rmdir( $target_path );
		} elseif ( 'dangling' === $case ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Clean dangling symlink.
			unlink( $target_path );
		} elseif ( 'symlink_dir' === $case ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Clean live target symlink.
			unlink( $target_path );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Clean symlink target directory.
			rmdir( $root . '/symlink-real-' . $slug );
		}
	}

	// Locked TOCTOU refusal when target folder, VCS checkout, or installed record appears between pre_lock and locked.
	foreach ( array(
		'disk'     => null,
		'vcs'      => FailureReason::TARGET_IS_WORKING_COPY,
		'registry' => null,
	) as $toctou => $expected_reason ) {
		RAN_WP_Branch_Updater_GuardState::reset( $root . '/themes', $root . '/tmp' );
		$seen = null;
		$lock = new RAN_WP_Branch_Updater_GuardLock(
			null,
			static function () use ( $toctou, $root ): void {
				if ( 'disk' === $toctou || 'vcs' === $toctou ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Simulate concurrent install creating folder before lock.
					mkdir( $root . '/plugins/demo', 0700, true );
					if ( 'vcs' === $toctou ) {
						// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Simulate concurrent VCS working copy.
						file_put_contents( $root . '/plugins/demo/.git', 'gitdir: /tmp/fake' );
					}
				} else {
					RAN_WP_Branch_Updater_GuardState::$disk_plugins['demo/demo.php'] = array( 'Version' => '1.0.0' );
				}
			}
		);
		$res  = $runner->deploy_plugin( 'demo', 'ref-1', $copy_zip( $plugin_zip, $seen ), new BranchDeploymentOptions( operation: 'install', subdirectory: 'demo', lock: $lock ) );
		$assert( Outcome::POLICY_BLOCKED === $res['outcome'] && $expected_reason === $res['reason'] && ! $res['cleanup_failed'] && 1 === $lock->calls && 0 === RAN_WP_Branch_Updater_GuardState::$executes && is_string( $seen ) && ! is_dir( dirname( $seen ) ), 'locked TOCTOU install refused (' . $toctou . ')' );
		if ( 'vcs' === $toctou ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Clean TOCTOU .git marker.
			unlink( $root . '/plugins/demo/.git' );
		}
		if ( 'disk' === $toctou || 'vcs' === $toctou ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Clean TOCTOU folder.
			rmdir( $root . '/plugins/demo' );
		}
	}

	// 2. Reject empty, whitespace, and control-character $resolved_ref in PreparedArchive and deploy_plugin()/deploy_theme() before download/lock.
	$target_for_ref = new BranchTarget( 'plugin', 'demo', 'install', 'demo' );
	$noop           = static function (): void {};
	foreach ( array( '', '   ', "\t", "main\n", "main\0", "ref\x7F" ) as $bad_ref ) {
		$throws_invalid( static fn () => PreparedArchive::download_and_validate( $bad_ref, $noop, $target_for_ref, $root . '/explicit' ), 'PreparedArchive ref' );
		$throws_invalid( static fn () => $runner->deploy_plugin( 'demo', $bad_ref, $noop, new BranchDeploymentOptions( operation: 'install' ) ), 'deploy_plugin() ref' );
		$throws_invalid( static fn () => $runner->deploy_theme( 'alt', $bad_ref, $noop, new BranchDeploymentOptions( operation: 'install' ) ), 'deploy_theme() ref' );
	}
	$assert( array() === glob( $root . '/tmp/ran-branch-updater-*' ), 'invalid resolved_ref creates no default staging dir' );

	// 3. Per-run random default staging dir: unique per run, removed on success & ambiguous throw, cleanup_failed propagation, explicit dir preserved.
	RAN_WP_Branch_Updater_GuardState::reset( $root . '/themes', $root . '/tmp' );
	$seen_a = null;
	$seen_b = null;
	$res_a  = $runner->deploy_plugin( 'demo', 'ref-a', $copy_zip( $plugin_zip, $seen_a ), new BranchDeploymentOptions( operation: 'install', subdirectory: 'demo', lock: new RAN_WP_Branch_Updater_GuardLock() ) );
	RAN_WP_Branch_Updater_GuardState::reset( $root . '/themes', $root . '/tmp' );
	$res_b = $runner->deploy_plugin( 'demo', 'ref-b', $copy_zip( $plugin_zip, $seen_b ), new BranchDeploymentOptions( operation: 'install', subdirectory: 'demo', lock: new RAN_WP_Branch_Updater_GuardLock() ) );
	$assert( Outcome::DEPLOYED === $res_a['outcome'] && Outcome::DEPLOYED === $res_b['outcome'] && is_string( $seen_a ) && is_string( $seen_b ) && dirname( $seen_a ) !== dirname( $seen_b ) && ! is_dir( dirname( $seen_a ) ) && ! is_dir( dirname( $seen_b ) ), 'default staging dir is unique per run and removed on normal completion' );

	foreach ( array( false, true ) as $with_stray ) {
		RAN_WP_Branch_Updater_GuardState::reset( $root . '/themes', $root . '/tmp' );
		$seen_ambig   = null;
		$caught_ambig = null;
		$extra        = $with_stray ? static function ( string $dest ): void {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Drop stray file to force rmdir failure on ambiguous throw.
			file_put_contents( dirname( $dest ) . '/stray.tmp', 'keep' );
		} : null;
		try {
			$runner->deploy_plugin( 'demo', 'ref-ambig', $copy_zip( $plugin_zip, $seen_ambig, $extra ), new BranchDeploymentOptions( operation: 'install', subdirectory: 'demo', lock: new RAN_WP_Branch_Updater_GuardLock( BranchFailure::ambiguous( FailureReason::LOCK_STORAGE ) ) ) );
		} catch ( BranchFailure $err ) {
			$caught_ambig = $err;
		}
		$assert( $caught_ambig instanceof BranchFailure && $caught_ambig->ambiguous && FailureReason::LOCK_STORAGE === $caught_ambig->reason && $caught_ambig->cleanup_failed === $with_stray && is_string( $seen_ambig ) && is_dir( dirname( $seen_ambig ) ) === $with_stray, 'ambiguous BranchFailure default staging cleanup (stray=' . ( $with_stray ? 'yes' : 'no' ) . ')' );
		if ( $with_stray ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Clean stray file and staging dir.
			unlink( dirname( $seen_ambig ) . '/stray.tmp' ) && rmdir( dirname( $seen_ambig ) );
		}
	}

	foreach ( array(
		array( 'deployed', true, Outcome::DEPLOYED, FailureReason::CLEANUP_ALSO_FAILED ),
		array( 'zip_invalid', false, Outcome::ARCHIVE_DOWNLOAD_FAILED, FailureReason::ZIP_INVALID ),
	) as [$label, $write_zip, $expected_out, $expected_reason] ) {
		RAN_WP_Branch_Updater_GuardState::reset( $root . '/themes', $root . '/tmp' );
		$seen_stray = null;
		$drop_stray = static function ( string $dest ) use ( &$seen_stray ): void {
			$seen_stray = $dest;
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Drop stray file to force rmdir failure.
			file_put_contents( dirname( $dest ) . '/stray.tmp', 'keep' );
		};
		$res_stray  = $runner->deploy_plugin( 'demo', 'ref-stray', $write_zip ? $copy_zip( $plugin_zip, $seen_stray, $drop_stray ) : $drop_stray, new BranchDeploymentOptions( operation: 'install', subdirectory: 'demo', lock: new RAN_WP_Branch_Updater_GuardLock() ) );
		$assert( $expected_out === $res_stray['outcome'] && $res_stray['cleanup_failed'] && $expected_reason === $res_stray['reason'] && is_string( $seen_stray ) && is_dir( dirname( $seen_stray ) ), 'non-empty default staging dir sets cleanup_failed=true (' . $label . ')' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove stray fixture file and staging dir.
		unlink( dirname( $seen_stray ) . '/stray.tmp' ) && rmdir( dirname( $seen_stray ) );
	}

	RAN_WP_Branch_Updater_GuardState::reset( $root . '/themes', $root . '/tmp' );
	$res_exp = $runner->deploy_plugin( 'demo', 'ref-exp', $copy_zip( $plugin_zip ), new BranchDeploymentOptions( operation: 'install', staging_directory: $root . '/explicit', subdirectory: 'demo', lock: new RAN_WP_Branch_Updater_GuardLock() ) );
	$assert( Outcome::DEPLOYED === $res_exp['outcome'] && ! $res_exp['cleanup_failed'] && is_dir( $root . '/explicit' ), 'explicit caller-supplied staging directory is preserved untouched' );

	// 4. Parent-directory VCS checkout guard (O-B2): refused by default, allowed with opt-in, while direct target .git remains unconditional.
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Place VCS marker in parent plugins directory.
	file_put_contents( $root . '/plugins/.git', 'gitdir: /tmp/parent' );
	try {
		RAN_WP_Branch_Updater_GuardState::reset( $root . '/themes', $root . '/tmp' );
		$res_parent_refused = $runner->deploy_plugin( 'demo', 'ref-parent', $copy_zip( $plugin_zip ), new BranchDeploymentOptions( operation: 'install', subdirectory: 'demo', lock: new RAN_WP_Branch_Updater_GuardLock() ) );
		$assert( Outcome::POLICY_BLOCKED === $res_parent_refused['outcome'] && FailureReason::PARENT_VCS_CHECKOUT === $res_parent_refused['reason'] && 0 === RAN_WP_Branch_Updater_GuardState::$executes, 'parent-directory VCS checkout is refused by default with PARENT_VCS_CHECKOUT' );

		RAN_WP_Branch_Updater_GuardState::reset( $root . '/themes', $root . '/tmp' );
		$res_parent_allowed = $runner->deploy_plugin( 'demo', 'ref-parent-optin', $copy_zip( $plugin_zip ), new BranchDeploymentOptions( operation: 'install', subdirectory: 'demo', allow_parent_vcs_checkout: true, lock: new RAN_WP_Branch_Updater_GuardLock() ) );
		$assert( Outcome::DEPLOYED === $res_parent_allowed['outcome'] && 1 === RAN_WP_Branch_Updater_GuardState::$executes, 'parent-directory VCS checkout proceeds when allow_parent_vcs_checkout is true' );

		// Direct target .git stays unconditionally refused even when allow_parent_vcs_checkout is true.
		RAN_WP_Branch_Updater_GuardState::reset( $root . '/themes', $root . '/tmp' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create target folder with direct .git marker.
		mkdir( $root . '/plugins/demo', 0700, true );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Direct target VCS marker.
		file_put_contents( $root . '/plugins/demo/.git', 'gitdir: /tmp/direct' );
		$res_direct = $runner->deploy_plugin( 'demo', 'ref-direct', $copy_zip( $plugin_zip ), new BranchDeploymentOptions( operation: 'install', subdirectory: 'demo', allow_parent_vcs_checkout: true, lock: new RAN_WP_Branch_Updater_GuardLock() ) );
		$assert( Outcome::POLICY_BLOCKED === $res_direct['outcome'] && FailureReason::TARGET_IS_WORKING_COPY === $res_direct['reason'] && 0 === RAN_WP_Branch_Updater_GuardState::$executes, 'direct target .git stays unconditionally refused with TARGET_IS_WORKING_COPY even with allow_parent_vcs_checkout' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Clean direct target .git fixture.
		unlink( $root . '/plugins/demo/.git' ) && rmdir( $root . '/plugins/demo' );
	} finally {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Clean parent .git marker.
		unlink( $root . '/plugins/.git' );
	}

	// 5. Non-direct filesystem fails closed pre-lock with PREFLIGHT_FAILED/FILESYSTEM_UNSUPPORTED before downloading or locking.
	RAN_WP_Branch_Updater_GuardState::reset( $root . '/themes', $root . '/tmp' );
	$fs_dl   = false;
	$fs_lock = new RAN_WP_Branch_Updater_GuardLock();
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
		$assert(
			Outcome::PREFLIGHT_FAILED === $fs_res['outcome']
				&& FailureReason::FILESYSTEM_UNSUPPORTED === $fs_res['reason']
				&& ! $fs_dl
				&& 0 === $fs_lock->calls
				&& 0 === RAN_WP_Branch_Updater_GuardState::$executes,
			'non-direct filesystem refuses deploy_plugin() pre-lock with PREFLIGHT_FAILED/FILESYSTEM_UNSUPPORTED'
		);
	} finally {
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore standalone fixture $wp_filesystem global.
		$GLOBALS['wp_filesystem'] = null;
	}
	// 6. Abrupt termination during deploy_plugin() runs BranchDeploymentRunner's shutdown:PHP_INT_MAX-1 owned staging-dir cleanup after PreparedArchive's shutdown:PHP_INT_MAX-2 archive unlink.
	$owned_report = $root . '/owned-staging-report.txt';
	// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open -- Fresh child PHP process proves real deploy_plugin() default staging-dir shutdown cleanup.
	$owned_proc = proc_open(
		array( PHP_BINARY, __FILE__, '--fatal-owned-staging-probe', $owned_report ),
		array(
			0 => array( 'pipe', 'r' ),
			1 => array( 'pipe', 'w' ),
			2 => array( 'pipe', 'w' ),
		),
		$owned_pipes
	);
	$assert( is_resource( $owned_proc ), 'can start owned-staging shutdown probe' );
	if ( is_resource( $owned_proc ) ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close child stdin pipe.
		fclose( $owned_pipes[0] );
		stream_get_contents( $owned_pipes[1] );
		stream_get_contents( $owned_pipes[2] );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close child stdout pipe.
		fclose( $owned_pipes[1] );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close child stderr pipe.
		fclose( $owned_pipes[2] );
		$owned_exit = proc_close( $owned_proc );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read local report written by child shutdown handler.
		$owned_raw = is_file( $owned_report ) ? file_get_contents( $owned_report ) : false;
		if ( is_file( $owned_report ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove child probe report.
			unlink( $owned_report );
		}
		$assert( 0 !== $owned_exit && '1,0,0' === trim( (string) $owned_raw ), 'abrupt termination during deploy_plugin() removes both staged archive and default owned staging directory on shutdown' );
	}

	// 7. StandaloneWordPressHost::assert_mutation_allowed() passes require_wordpress: true to is_direct_filesystem_available(), failing closed when get_filesystem_method() is absent.
	$fs_probe = $root . '/fs-absent-probe.php';
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write isolated child probe verifying fail-closed direct-filesystem check without get_filesystem_method().
	file_put_contents(
		$fs_probe,
		'<?php require $argv[1];'
		. '$target = new \RAN\WPBranchUpdater\V1\Runtime\BranchTarget( "plugin", "demo", "install" );'
		. '$host = new \RAN\WPBranchUpdater\V1\Runtime\StandaloneWordPressHost( $target, static fn (): never => throw new \RuntimeException( "unused" ), new \RAN\WPBranchUpdater\V1\WordPress\WordPressUpdaterLock() );'
		. 'try { $host->assert_mutation_allowed(); echo "ALLOW"; } catch ( \RAN\WPBranchUpdater\V1\Runtime\BranchFailure $e ) { echo ( $e->outcome?->value ?? "" ) . ":" . ( $e->reason?->value ?? "" ); }'
	);
	// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open -- Run isolated child process without get_filesystem_method() stub.
	$fs_proc = proc_open(
		array( PHP_BINARY, $fs_probe, dirname( __DIR__ ) . '/vendor/autoload.php' ),
		array(
			0 => array( 'pipe', 'r' ),
			1 => array( 'pipe', 'w' ),
			2 => array( 'pipe', 'w' ),
		),
		$fs_pipes
	);
	$assert( is_resource( $fs_proc ), 'can start missing-filesystem-api probe' );
	if ( is_resource( $fs_proc ) ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close child stdin pipe.
		fclose( $fs_pipes[0] );
		$fs_out = trim( (string) stream_get_contents( $fs_pipes[1] ) );
		stream_get_contents( $fs_pipes[2] );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close child stdout pipe.
		fclose( $fs_pipes[1] );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close child stderr pipe.
		fclose( $fs_pipes[2] );
		$assert( 0 === proc_close( $fs_proc ) && 'preflight_failed:filesystem_unsupported' === $fs_out, 'StandaloneWordPressHost refuses missing get_filesystem_method() with PREFLIGHT_FAILED/FILESYSTEM_UNSUPPORTED' );
	}
} finally {
	if ( is_dir( $root ) ) {
		foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST ) as $entry ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir, WordPress.WP.AlternativeFunctions.unlink_unlink -- Clean isolated fixture tree.
			( $entry->isLink() || ! $entry->isDir() ) ? unlink( $entry->getPathname() ) : rmdir( $entry->getPathname() );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Clean isolated fixture root.
		rmdir( $root );
	}
}

echo "PASS 1.0 runner install-guard, working-copy preservation, resolved_ref, and per-run default staging dir proofs\n";
