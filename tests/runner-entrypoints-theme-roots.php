<?php
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Standalone process-local variables never enter WordPress runtime; declarations remain checked.
declare(strict_types=1);

require dirname( __DIR__ ) . '/vendor/autoload.php';
require_once __DIR__ . '/Support/WordPressErrorStub.php';
require_once __DIR__ . '/Support/WordPressThemeStub.php';

use RAN\WPBranchUpdater\V1\Runtime\BranchDeploymentOptions;
use RAN\WPBranchUpdater\V1\Runtime\BranchDeploymentRunner;
use RAN\WPBranchUpdater\V1\Runtime\Outcome;
use RAN\WPBranchUpdater\V1\WordPress\WordPressCorePackageExecutor;
use RAN\WPBranchUpdater\V1\WordPress\WordPressUpdaterLock;

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Standalone theme-roots entrypoint state holder.
final class RAN_WP_Branch_Updater_ThemeRootState {
	/** @var array<string,callable> */
	public static array $filters = array();
	/** @var array<string,callable> */
	public static array $actions = array();
	/** @var array<string,string> */
	public static array $disk_themes = array();
	/** @var array<string,string> */
	public static array $theme_roots   = array();
	public static string $default_root = '';
	public static string $temp_dir     = '';

	/** @param array<string,string> $theme_roots */
	public static function reset( string $default_root, string $temp_dir, array $theme_roots = array() ): void {
		self::$filters      = array();
		self::$actions      = array();
		self::$disk_themes  = array();
		WP_Theme::$themes   = array();
		self::$default_root = $default_root;
		self::$theme_roots  = $theme_roots;
		self::$temp_dir     = $temp_dir;
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Lock double for theme-roots entrypoint proof.
final class RAN_WP_Branch_Updater_ThemeRootLock extends WordPressUpdaterLock {
	public function run( callable $operation ): mixed {
		return $operation();
	}
}

// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound, Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- WordPress hook stubs.
function add_filter( string $hook_name, callable $callback, int $priority = 10, int $accepted_args = 1 ): bool {
	RAN_WP_Branch_Updater_ThemeRootState::$filters[ $hook_name ] = $callback;
	return true;
}
// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound, Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- WordPress hook stubs.
function remove_filter( string $hook_name, callable $callback, int $priority = 10 ): bool {
	unset( RAN_WP_Branch_Updater_ThemeRootState::$filters[ $hook_name ] );
	return true;
}
// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound, Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- WordPress hook stubs.
function add_action( string $hook_name, callable $callback, int $priority = 10, int $accepted_args = 1 ): bool {
	RAN_WP_Branch_Updater_ThemeRootState::$actions[ $hook_name ] = $callback;
	return true;
}
// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound, Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- WordPress hook stubs.
function remove_action( string $hook_name, callable $callback, int $priority = 10 ): bool {
	unset( RAN_WP_Branch_Updater_ThemeRootState::$actions[ $hook_name ] );
	return true;
}
/** @param callable|string|array<int,mixed>|false $callback */
// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound, Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- WordPress hook stubs.
function has_action( string $hook_name, callable|string|array|false $callback = false ): int|false {
	return isset( RAN_WP_Branch_Updater_ThemeRootState::$actions[ $hook_name ] ) ? 10 : false;
}
// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress temp-dir stub.
function get_temp_dir(): string {
	return RAN_WP_Branch_Updater_ThemeRootState::$temp_dir;
}
// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress filesystem stub.
function get_filesystem_method(): string {
	return 'direct';
}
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
// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress theme root stub with per-slug lookup.
function get_theme_root( string $stylesheet_or_template = '' ): string {
	if ( '' !== $stylesheet_or_template && isset( RAN_WP_Branch_Updater_ThemeRootState::$theme_roots[ $stylesheet_or_template ] ) ) {
		return RAN_WP_Branch_Updater_ThemeRootState::$theme_roots[ $stylesheet_or_template ];
	}
	return RAN_WP_Branch_Updater_ThemeRootState::$default_root;
}
// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress theme cache stub.
function wp_clean_themes_cache( bool $clear_update_cache = true ): void {
	if ( ! $clear_update_cache ) {
		WP_Theme::$themes = RAN_WP_Branch_Updater_ThemeRootState::$disk_themes;
	}
}

$assert = static function ( bool $actual, string $message ): void {
	if ( ! $actual ) {
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- CLI assertion diagnostics are not HTML.
		throw new RuntimeException( 'FAIL: ' . $message );
	}
};

$tmp  = realpath( sys_get_temp_dir() );
$root = ( is_string( $tmp ) ? $tmp : sys_get_temp_dir() ) . '/ran-branch-entrypoints-theme-roots-' . bin2hex( random_bytes( 4 ) );
foreach ( array( '/tmp', '/themes/dup', '/themes/nested/deep', '/secondary/alt', '/secondary/dup', '/secondary-sibling/alt', '/outside' ) as $dir ) {
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create isolated theme-root fixture directories.
	mkdir( $root . $dir, 0700, true );
}
foreach ( array(
	'/themes/dup/style.css'         => "/* Theme Name: Dup Primary */\n",
	'/themes/nested/deep/style.css' => "/* Theme Name: Deep */\n",
	'/secondary/alt/style.css'      => "/* Theme Name: Alt */\n",
	'/secondary/dup/style.css'      => "/* Theme Name: Dup Secondary */\n",
	'/outside/style.css'            => "/* Theme Name: Outside */\n",
) as $rel_file => $contents ) {
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Create theme stylesheet fixtures.
	file_put_contents( $root . $rel_file, $contents );
}
$long_alias = $root . '/very-long-symlink-alias-to-primary-themes-root';
symlink( $root . '/themes', $long_alias );
symlink( $root . '/outside', $root . '/secondary/linked' );
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- WordPress defines WP_CONTENT_DIR.
define( 'WP_CONTENT_DIR', $root );

$make_zip       = static function ( string $slug ) use ( $root ): string {
	$path = $root . '/' . $slug . '.zip';
	$zip  = new ZipArchive();
	$zip->open( $path, ZipArchive::CREATE | ZipArchive::OVERWRITE );
	$zip->addFromString( 'repository/' . $slug . '/style.css', "/*\nTheme Name: " . $slug . "\nVersion: 2.0.0\n*/\n" );
	$zip->close();
	return $path;
};
$copy_zip       = static function ( string $source ): Closure {
	return static function ( string $dest, int $max ) use ( $source ): void {
		unset( $max );
		copy( $source, $dest );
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
	$alt_zip  = $make_zip( 'alt' );
	$deep_zip = $make_zip( 'deep' );
	$runner   = new BranchDeploymentRunner(
		new WordPressCorePackageExecutor(
			static function ( string $action, string $type, string $archive_path, ?object $offer ): mixed {
				unset( $offer );
				$slug  = (string) array_key_first( RAN_WP_Branch_Updater_ThemeRootState::$disk_themes );
				$extra = array(
					'type'   => $type,
					'action' => $action,
					'theme'  => $slug,
				);
				if ( is_callable( RAN_WP_Branch_Updater_ThemeRootState::$filters['upgrader_pre_download'] ?? null ) ) {
					( RAN_WP_Branch_Updater_ThemeRootState::$filters['upgrader_pre_download'] )( false, $archive_path, null, $extra );
				}
				RAN_WP_Branch_Updater_ThemeRootState::$disk_themes[ $slug ] = '2.0.0';
				if ( is_callable( RAN_WP_Branch_Updater_ThemeRootState::$actions['upgrader_process_complete'] ?? null ) ) {
					( RAN_WP_Branch_Updater_ThemeRootState::$actions['upgrader_process_complete'] )( new stdClass(), $extra );
				}
				return true;
			}
		),
		$root . '/.maintenance'
	);

	// Register primary, longer symlink-aliased primary, secondary, and nested theme roots (plus non-string/blank noise).
	// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Standalone CLI fixture models WordPress $wp_theme_directories global.
	$GLOBALS['wp_theme_directories'] = array( $long_alias, $root . '/themes', $root . '/secondary', $root . '/themes/nested', '', 123 );
	$root_map                        = array(
		'alt'  => $root . '/secondary',
		'deep' => $root . '/themes/nested',
		'dup'  => $root . '/themes',
	);
	$noop                            = static function (): void {};

	// 1. Secondary-root update succeeds when get_theme_root( $slug ) resolves to that secondary root.
	RAN_WP_Branch_Updater_ThemeRootState::reset( $root . '/themes', $root . '/tmp', $root_map );
	RAN_WP_Branch_Updater_ThemeRootState::$disk_themes['alt'] = '1.0.0';
	$assert( Outcome::DEPLOYED === $runner->deploy_theme( $root . '/secondary/alt/style.css', 'ref-sec', $copy_zip( $alt_zip ), new BranchDeploymentOptions( subdirectory: 'alt', lock: new RAN_WP_Branch_Updater_ThemeRootLock() ) )['outcome'], 'secondary root update succeeds when get_theme_root($slug) matches' );

	// 2. Nested theme root under a longer symlink-aliased parent root matches cleanly via both canonical and aliased paths.
	foreach ( array( $root . '/themes/nested/deep/style.css', $long_alias . '/nested/deep/style.css' ) as $nested_style ) {
		RAN_WP_Branch_Updater_ThemeRootState::reset( $root . '/themes', $root . '/tmp', $root_map );
		RAN_WP_Branch_Updater_ThemeRootState::$disk_themes['deep'] = '1.0.0';
		$assert( Outcome::DEPLOYED === $runner->deploy_theme( $nested_style, 'ref-nested', $copy_zip( $deep_zip ), new BranchDeploymentOptions( subdirectory: 'deep', lock: new RAN_WP_Branch_Updater_ThemeRootLock() ) )['outcome'], 'nested theme root matches under longer symlink-aliased parent: ' . basename( dirname( dirname( $nested_style ) ) ) );
	}

	// 3. Duplicate-slug update targeting secondary root when primary root wins in get_theme_root( $slug ) is refused.
	RAN_WP_Branch_Updater_ThemeRootState::reset( $root . '/themes', $root . '/tmp', $root_map );
	RAN_WP_Branch_Updater_ThemeRootState::$disk_themes['dup'] = '1.0.0';
	$throws_invalid( static fn () => $runner->deploy_theme( $root . '/secondary/dup/style.css', 'ref-dup', $noop, new BranchDeploymentOptions( subdirectory: 'dup' ) ), 'duplicate-slug update targeting shadowed secondary root' );

	// 4. Secondary-root absolute path on install is refused (Core always installs into default get_theme_root()).
	RAN_WP_Branch_Updater_ThemeRootState::reset( $root . '/themes', $root . '/tmp', $root_map );
	$throws_invalid( static fn () => $runner->deploy_theme( $root . '/secondary/alt/style.css', 'ref-inst', $noop, new BranchDeploymentOptions( operation: 'install', subdirectory: 'alt' ) ), 'secondary-root path on install' );
	$throws_invalid( static fn () => $runner->deploy_theme( $root . '/themes/nested/deep/style.css', 'ref-inst', $noop, new BranchDeploymentOptions( operation: 'install', subdirectory: 'deep' ) ), 'nested secondary-root path on install' );

	// 5. Sibling prefix and symlink escape against secondary root are refused.
	$throws_invalid( static fn () => $runner->deploy_theme( $root . '/secondary-sibling/alt/style.css', 'ref', $noop ), 'secondary root sibling prefix' );
	$throws_invalid( static fn () => $runner->deploy_theme( $root . '/secondary/linked/style.css', 'ref', $noop ), 'secondary root symlink escape' );
	unset( $GLOBALS['wp_theme_directories'] );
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

echo "PASS 1.0 runner deploy_theme() secondary, nested-aliased, duplicate-slug, and install root verification proofs\n";
