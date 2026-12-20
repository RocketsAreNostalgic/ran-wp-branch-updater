<?php
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Standalone process-local variables never enter WordPress runtime; declarations remain checked.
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
use RAN\WPBranchUpdater\V1\WordPress\WordPressCorePackageExecutor;
use RAN\WPBranchUpdater\V1\WordPress\WordPressUpdaterLock;

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Standalone entrypoint guards state holder.
final class RAN_WP_Branch_Updater_GuardState {
	/** @var array<string,callable> */
	public static array $filters = array();
	/** @var array<string,callable> */
	public static array $actions = array();
	/** @var array<string,array<string,string>> */
	public static array $disk_plugins = array();
	/** @var array<string,string> */
	public static array $disk_themes = array();
	public static string $theme_root = '';
	public static string $temp_dir   = '';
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
	RAN_WP_Branch_Updater_GuardState::$actions[ $hook_name ] = $callback;
	return true;
}
// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound, Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- WordPress hook stubs.
function remove_action( string $hook_name, callable $callback, int $priority = 10 ): bool {
	unset( RAN_WP_Branch_Updater_GuardState::$actions[ $hook_name ] );
	return true;
}
/** @param callable|string|array<int,mixed>|false $callback */
// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound, Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- WordPress hook stubs.
function has_action( string $hook_name, callable|string|array|false $callback = false ): int|false {
	return isset( RAN_WP_Branch_Updater_GuardState::$actions[ $hook_name ] ) ? 10 : false;
}
// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress temp-dir stub.
function get_temp_dir(): string {
	return RAN_WP_Branch_Updater_GuardState::$temp_dir;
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

$root = __DIR__ . '/build/runner-entrypoints-guards-' . bin2hex( random_bytes( 4 ) );
foreach ( array( '/tmp', '/explicit', '/plugins', '/themes/nested/deep', '/secondary/alt', '/secondary-sibling/alt', '/outside' ) as $dir ) {
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create isolated fixture directories.
	mkdir( $root . $dir, 0700, true );
}
// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Create secondary, nested, and outside theme fixtures.
file_put_contents( $root . '/secondary/alt/style.css', "/* Theme Name: Alt */\n" ) && file_put_contents( $root . '/themes/nested/deep/style.css', "/* Theme Name: Deep */\n" ) && file_put_contents( $root . '/outside/style.css', "/* Theme Name: Outside */\n" );
symlink( $root . '/outside', $root . '/secondary/linked' );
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
	$theme_zip  = $make_zip( 'theme', 'repository/alt/style.css', "/*\nTheme Name: Alt\nVersion: 2.0.0\n*/\n" );
	$deep_zip   = $make_zip( 'deep', 'repository/deep/style.css', "/*\nTheme Name: Deep\nVersion: 2.0.0\n*/\n" );
	$runner     = new BranchDeploymentRunner(
		new WordPressCorePackageExecutor(
			static function ( string $action, string $type, string $archive_path, ?object $offer ): mixed {
				unset( $offer );
				++RAN_WP_Branch_Updater_GuardState::$executes;
				$extra = array(
					'type'   => $type,
					'action' => $action,
				);
				if ( 'update' === $action ) {
					$extra[ $type ] = 'plugin' === $type ? 'demo/demo.php' : ( isset( RAN_WP_Branch_Updater_GuardState::$disk_themes['deep'] ) ? 'deep' : 'alt' );
				}
				if ( is_callable( RAN_WP_Branch_Updater_GuardState::$filters['upgrader_pre_download'] ?? null ) ) {
					( RAN_WP_Branch_Updater_GuardState::$filters['upgrader_pre_download'] )( false, $archive_path, null, $extra );
				}
				if ( 'plugin' === $type ) {
					RAN_WP_Branch_Updater_GuardState::$disk_plugins['demo/demo.php'] = array( 'Version' => '1.0.0' );
				} else {
					foreach ( array_keys( RAN_WP_Branch_Updater_GuardState::$disk_themes ) as $slug ) {
						RAN_WP_Branch_Updater_GuardState::$disk_themes[ $slug ] = '2.0.0';
					}
				}
				if ( is_callable( RAN_WP_Branch_Updater_GuardState::$actions['upgrader_process_complete'] ?? null ) ) {
					( RAN_WP_Branch_Updater_GuardState::$actions['upgrader_process_complete'] )( new stdClass(), $extra );
				}
				return true;
			}
		),
		$root . '/.maintenance'
	);

	// 1. Install pre-lock refusal over non-package folder, dangling symlink, case collision, and already-installed package.
	foreach ( array(
		array( 'plugin', 'demo', 'folder', $root . '/plugins/demo' ),
		array( 'plugin', 'demo', 'dangling', $root . '/plugins/demo' ),
		array( 'plugin', 'demo', 'case_alias', $root . '/plugins/Demo' ),
		array( 'plugin', 'demo', 'installed', $root . '/plugins/demo' ),
		array( 'theme', 'alt', 'folder', $root . '/themes/alt' ),
		array( 'theme', 'alt', 'installed', $root . '/themes/alt' ),
	) as [$pkg_type, $slug, $case, $target_path] ) {
		RAN_WP_Branch_Updater_GuardState::reset( $root . '/themes', $root . '/tmp' );
		if ( 'folder' === $case || 'case_alias' === $case ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create pre-existing non-package or case-colliding folder.
			mkdir( $target_path, 0700, true );
		} elseif ( 'dangling' === $case ) {
			symlink( $root . '/missing-target', $target_path );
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
		$res  = 'plugin' === $pkg_type ? $runner->plugin( $slug, 'ref-1', $cb, operation: 'install', subdirectory: $slug, lock: $lock ) : $runner->theme( $slug, 'ref-1', $cb, operation: 'install', subdirectory: $slug, lock: $lock );
		$assert( Outcome::POLICY_BLOCKED === $res['outcome'] && null === $res['reason'] && ! $res['cleanup_failed'] && ! $dl && 0 === $lock->calls && 0 === RAN_WP_Branch_Updater_GuardState::$executes && array() === glob( $root . '/tmp/ran-branch-updater-*' ), $pkg_type . ' install pre-lock refused (' . $case . ')' );
		if ( 'folder' === $case || 'case_alias' === $case ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Clean pre-existing folder.
			rmdir( $target_path );
		} elseif ( 'dangling' === $case ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Clean dangling symlink.
			unlink( $target_path );
		}
	}

	// Locked TOCTOU refusal when target folder or installed record appears between pre_lock and locked.
	foreach ( array( 'disk', 'registry' ) as $toctou ) {
		RAN_WP_Branch_Updater_GuardState::reset( $root . '/themes', $root . '/tmp' );
		$seen = null;
		$lock = new RAN_WP_Branch_Updater_GuardLock(
			null,
			static function () use ( $toctou, $root ): void {
				if ( 'disk' === $toctou ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Simulate concurrent install creating folder before lock.
					mkdir( $root . '/plugins/demo', 0700, true );
				} else {
					RAN_WP_Branch_Updater_GuardState::$disk_plugins['demo/demo.php'] = array( 'Version' => '1.0.0' );
				}
			}
		);
		$res  = $runner->plugin( 'demo', 'ref-1', $copy_zip( $plugin_zip, $seen ), operation: 'install', subdirectory: 'demo', lock: $lock );
		$assert( Outcome::POLICY_BLOCKED === $res['outcome'] && null === $res['reason'] && ! $res['cleanup_failed'] && 1 === $lock->calls && 0 === RAN_WP_Branch_Updater_GuardState::$executes && is_string( $seen ) && ! is_dir( dirname( $seen ) ), 'locked TOCTOU install refused (' . $toctou . ')' );
		if ( 'disk' === $toctou ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Clean TOCTOU folder.
			rmdir( $root . '/plugins/demo' );
		}
	}

	// 2. Reject empty, whitespace, and control-character $resolved_ref in PreparedArchive and plugin()/theme() before download/lock.
	$target_for_ref = new BranchTarget( 'plugin', 'demo', 'install', 'demo' );
	$noop           = static function (): void {};
	foreach ( array( '', '   ', "\t", "main\n", "main\0", "ref\x7F" ) as $bad_ref ) {
		$throws_invalid( static fn () => PreparedArchive::download_and_validate( $bad_ref, $noop, $target_for_ref, $root . '/explicit' ), 'PreparedArchive ref' );
		$throws_invalid( static fn () => $runner->plugin( 'demo', $bad_ref, $noop, operation: 'install' ), 'plugin() ref' );
		$throws_invalid( static fn () => $runner->theme( 'alt', $bad_ref, $noop, operation: 'install' ), 'theme() ref' );
	}
	$assert( array() === glob( $root . '/tmp/ran-branch-updater-*' ), 'invalid resolved_ref creates no default staging dir' );

	// 3. Secondary & nested registered theme roots in $GLOBALS['wp_theme_directories'] (plus sibling-prefix & symlink-escape rejections).
	// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Standalone CLI fixture models WordPress $wp_theme_directories global.
	$GLOBALS['wp_theme_directories'] = array( $root . '/themes', $root . '/secondary', $root . '/themes/nested', '', 123 );
	foreach ( array(
		array( 'alt', $root . '/secondary/alt/style.css', $theme_zip, 'secondary root' ),
		array( 'deep', $root . '/themes/nested/deep/style.css', $deep_zip, 'nested root longest-first' ),
	) as [$slug, $style_path, $zip_path, $label] ) {
		RAN_WP_Branch_Updater_GuardState::reset( $root . '/themes', $root . '/tmp' );
		RAN_WP_Branch_Updater_GuardState::$disk_themes[ $slug ] = '1.0.0';
		$assert( Outcome::DEPLOYED === $runner->theme( $style_path, 'ref-root', $copy_zip( $zip_path ), subdirectory: $slug, lock: new RAN_WP_Branch_Updater_GuardLock() )['outcome'], 'registered theme root accepted: ' . $label );
	}
	$throws_invalid( static fn () => $runner->theme( $root . '/secondary-sibling/alt/style.css', 'ref', $noop ), 'secondary root sibling prefix' );
	$throws_invalid( static fn () => $runner->theme( $root . '/secondary/linked/style.css', 'ref', $noop ), 'secondary root symlink escape' );
	unset( $GLOBALS['wp_theme_directories'] );

	// 4. Per-run random default staging dir: unique 32-hex per run, removed on success & ambiguous throw, cleanup_failed on non-empty, explicit dir preserved.
	RAN_WP_Branch_Updater_GuardState::reset( $root . '/themes', $root . '/tmp' );
	$seen_a = null;
	$seen_b = null;
	$res_a  = $runner->plugin( 'demo', 'ref-a', $copy_zip( $plugin_zip, $seen_a ), operation: 'install', subdirectory: 'demo', lock: new RAN_WP_Branch_Updater_GuardLock() );
	RAN_WP_Branch_Updater_GuardState::reset( $root . '/themes', $root . '/tmp' );
	$res_b = $runner->plugin( 'demo', 'ref-b', $copy_zip( $plugin_zip, $seen_b ), operation: 'install', subdirectory: 'demo', lock: new RAN_WP_Branch_Updater_GuardLock() );
	$assert( Outcome::DEPLOYED === $res_a['outcome'] && Outcome::DEPLOYED === $res_b['outcome'] && is_string( $seen_a ) && is_string( $seen_b ) && dirname( $seen_a ) !== dirname( $seen_b ) && ! is_dir( dirname( $seen_a ) ) && ! is_dir( dirname( $seen_b ) ), 'default staging dir is unique per run and removed on normal completion' );

	RAN_WP_Branch_Updater_GuardState::reset( $root . '/themes', $root . '/tmp' );
	$seen_ambig   = null;
	$caught_ambig = null;
	try {
		$runner->plugin( 'demo', 'ref-ambig', $copy_zip( $plugin_zip, $seen_ambig ), operation: 'install', subdirectory: 'demo', lock: new RAN_WP_Branch_Updater_GuardLock( BranchFailure::ambiguous( FailureReason::LOCK_STORAGE ) ) );
	} catch ( BranchFailure $err ) {
		$caught_ambig = $err;
	}
	$assert( $caught_ambig instanceof BranchFailure && $caught_ambig->ambiguous && FailureReason::LOCK_STORAGE === $caught_ambig->reason && is_string( $seen_ambig ) && ! is_dir( dirname( $seen_ambig ) ), 'ambiguous BranchFailure removes default staging dir in finally without masking exception' );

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
		$res_stray  = $runner->plugin( 'demo', 'ref-stray', $write_zip ? $copy_zip( $plugin_zip, $seen_stray, $drop_stray ) : $drop_stray, operation: 'install', subdirectory: 'demo', lock: new RAN_WP_Branch_Updater_GuardLock() );
		$assert( $expected_out === $res_stray['outcome'] && $res_stray['cleanup_failed'] && $expected_reason === $res_stray['reason'] && is_string( $seen_stray ) && is_dir( dirname( $seen_stray ) ), 'non-empty default staging dir sets cleanup_failed=true (' . $label . ')' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove stray fixture file and staging dir.
		unlink( dirname( $seen_stray ) . '/stray.tmp' ) && rmdir( dirname( $seen_stray ) );
	}

	RAN_WP_Branch_Updater_GuardState::reset( $root . '/themes', $root . '/tmp' );
	$res_exp = $runner->plugin( 'demo', 'ref-exp', $copy_zip( $plugin_zip ), operation: 'install', staging_directory: $root . '/explicit', subdirectory: 'demo', lock: new RAN_WP_Branch_Updater_GuardLock() );
	$assert( Outcome::DEPLOYED === $res_exp['outcome'] && ! $res_exp['cleanup_failed'] && is_dir( $root . '/explicit' ), 'explicit caller-supplied staging directory is preserved untouched' );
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

echo "PASS 1.0 runner install-guard, resolved_ref, secondary theme root, and per-run default staging dir proofs\n";
