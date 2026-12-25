<?php
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Standalone process-local variables never enter WordPress runtime; declarations remain checked.
declare(strict_types=1);

require dirname( __DIR__ ) . '/vendor/autoload.php';
require_once __DIR__ . '/Support/WordPressErrorStub.php';
require_once __DIR__ . '/Support/WordPressThemeStub.php';

use RAN\WPBranchUpdater\V1\Runtime\BranchDeploymentOptions;
use RAN\WPBranchUpdater\V1\Runtime\BranchDeploymentRunner;
use RAN\WPBranchUpdater\V1\Runtime\BranchFailure;
use RAN\WPBranchUpdater\V1\Runtime\BranchTarget;
use RAN\WPBranchUpdater\V1\Runtime\FailureReason;
use RAN\WPBranchUpdater\V1\Runtime\Outcome;
use RAN\WPBranchUpdater\V1\WordPress\WordPressCorePackageExecutor;
use RAN\WPBranchUpdater\V1\WordPress\WordPressUpdaterLock;

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Standalone theme entrypoint state holder.
final class RAN_WP_Branch_Updater_ThemeEntrypointState {
	/** @var array<string,callable> */
	public static array $filters = array();
	/** @var array<string,callable> */
	public static array $actions = array();
	/** @var array<string,string> */
	public static array $disk_themes    = array();
	public static string $stylesheet    = 'default-theme';
	public static string $template      = 'default-theme';
	public static string $theme_root    = '';
	public static string $temp_dir      = '';
	public static bool $multisite       = false;
	public static bool $switched        = false;
	public static bool $fail_exec       = false;
	public static ?bool $set_net_allow  = null;
	public static ?bool $file_mods      = null;
	public static ?string $file_mod_ctx = null;
	public static int $cache_clears     = 0;
	public static int $executes         = 0;
	public static string $next_version  = '1.0.0';

	public static function theme_version( string $slug ): ?string {
		return self::$disk_themes[ $slug ] ?? null;
	}

	public static function reset( string $theme_root, string $temp_dir ): void {
		self::$filters             = array();
		self::$actions             = array();
		self::$disk_themes         = array();
		WP_Theme::$themes          = array();
		WP_Theme::$network_allowed = array();
		self::$stylesheet          = 'default-theme';
		self::$template            = 'default-theme';
		self::$theme_root          = $theme_root;
		self::$temp_dir            = $temp_dir;
		self::$multisite           = false;
		self::$switched            = false;
		self::$fail_exec           = false;
		self::$set_net_allow       = null;
		self::$file_mods           = null;
		self::$file_mod_ctx        = null;
		self::$cache_clears        = 0;
		self::$executes            = 0;
		self::$next_version        = '1.0.0';
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Lock double for theme entrypoint proof.
final class RAN_WP_Branch_Updater_ThemeEntrypointLock extends WordPressUpdaterLock {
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
	RAN_WP_Branch_Updater_ThemeEntrypointState::$filters[ $hook_name ] = $callback;
	return true;
}
// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound, Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- WordPress hook stubs.
function remove_filter( string $hook_name, callable $callback, int $priority = 10 ): bool {
	unset( RAN_WP_Branch_Updater_ThemeEntrypointState::$filters[ $hook_name ] );
	return true;
}
// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound, Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- WordPress hook stubs.
function add_action( string $hook_name, callable $callback, int $priority = 10, int $accepted_args = 1 ): bool {
	RAN_WP_Branch_Updater_ThemeEntrypointState::$actions[ $hook_name ] = $callback;
	return true;
}
// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound, Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- WordPress hook stubs.
function remove_action( string $hook_name, callable $callback, int $priority = 10 ): bool {
	unset( RAN_WP_Branch_Updater_ThemeEntrypointState::$actions[ $hook_name ] );
	return true;
}
/** @param callable|string|array<int,mixed>|false $callback */
// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound, Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- WordPress hook stubs.
function has_action( string $hook_name, callable|string|array|false $callback = false ): int|false {
	return isset( RAN_WP_Branch_Updater_ThemeEntrypointState::$actions[ $hook_name ] ) ? 10 : false;
}
// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress policy stubs.
function is_multisite(): bool {
	return RAN_WP_Branch_Updater_ThemeEntrypointState::$multisite;
}
// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress policy stubs.
function ms_is_switched(): bool {
	return RAN_WP_Branch_Updater_ThemeEntrypointState::$switched;
}
// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress policy stubs.
function wp_is_file_mod_allowed( string $context ): bool {
	RAN_WP_Branch_Updater_ThemeEntrypointState::$file_mod_ctx = $context;
	if ( null !== RAN_WP_Branch_Updater_ThemeEntrypointState::$file_mods ) {
		return RAN_WP_Branch_Updater_ThemeEntrypointState::$file_mods;
	}
	return ! ( defined( 'DISALLOW_FILE_MODS' ) && (bool) constant( 'DISALLOW_FILE_MODS' ) );
}
// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress filesystem stub.
function get_filesystem_method(): string {
	return 'direct';
}
// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress temp-dir stub.
function get_temp_dir(): string {
	return RAN_WP_Branch_Updater_ThemeEntrypointState::$temp_dir;
}
// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress theme stubs.
function wp_get_theme( string $stylesheet = '' ): WP_Theme {
	return new WP_Theme( $stylesheet );
}
// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress theme stubs.
function get_stylesheet(): string {
	return RAN_WP_Branch_Updater_ThemeEntrypointState::$stylesheet;
}
// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress theme stubs.
function get_template(): string {
	return RAN_WP_Branch_Updater_ThemeEntrypointState::$template;
}
// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound, Generic.CodeAnalysis.UnusedFunctionParameter.Found -- WordPress theme root stub.
function get_theme_root( string $stylesheet_or_template = '' ): string {
	return RAN_WP_Branch_Updater_ThemeEntrypointState::$theme_root;
}
// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress theme cache stub.
function wp_clean_themes_cache( bool $clear_update_cache = true ): void {
	if ( ! $clear_update_cache ) {
		++RAN_WP_Branch_Updater_ThemeEntrypointState::$cache_clears;
		WP_Theme::$themes = RAN_WP_Branch_Updater_ThemeEntrypointState::$disk_themes;
	}
}

$assert = static function ( bool $actual, string $message ): void {
	if ( ! $actual ) {
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- CLI assertion diagnostics are not HTML.
		throw new RuntimeException( 'FAIL: ' . $message );
	}
};

$tmp  = realpath( sys_get_temp_dir() );
$root = ( is_string( $tmp ) ? $tmp : sys_get_temp_dir() ) . '/ran-branch-entrypoints-theme-' . bin2hex( random_bytes( 4 ) );
foreach ( array( '/tmp', '/themes/demo', '/themes-demo', '/outside' ) as $dir ) {
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create isolated test directories.
	mkdir( $root . $dir, 0700, true );
}
// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Create outside target for symlink escape containment check.
file_put_contents( $root . '/outside/style.css', "/* Theme Name: Outside */\n" );
symlink( $root . '/outside', $root . '/themes/linked' );
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- WordPress defines WP_CONTENT_DIR for theme-root fallback.
define( 'WP_CONTENT_DIR', $root );
$make_zip       = static function ( string $name, string $contents ) use ( $root ): string {
	$path = $root . '/' . $name . '.zip';
	$zip  = new ZipArchive();
	$zip->open( $path, ZipArchive::CREATE | ZipArchive::OVERWRITE );
	$zip->addFromString( 'repository/demo/style.css', $contents );
	$zip->close();
	return $path;
};
$copy_zip       = static function ( string $source, ?string &$seen_dest = null ): Closure {
	return static function ( string $dest, int $max ) use ( $source, &$seen_dest ): void {
		unset( $max );
		$seen_dest = $dest;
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
	$zip_v1 = $make_zip( 't1', "/*\nTheme Name: Demo\nVersion: 1.0.0\n*/\n" );
	$zip_v2 = $make_zip( 't2', "/*\nTheme Name: Demo\nVersion: 2.0.0\n*/\n" );
	$runner = new BranchDeploymentRunner(
		new WordPressCorePackageExecutor(
			static function ( string $action, string $type, string $archive_path, ?object $offer ): mixed {
				unset( $offer );
				++RAN_WP_Branch_Updater_ThemeEntrypointState::$executes;
				$extra = array(
					'type'   => $type,
					'action' => $action,
				);
				if ( 'update' === $action ) {
					$extra['theme'] = 'demo';
				}
				$pre = RAN_WP_Branch_Updater_ThemeEntrypointState::$filters['upgrader_pre_download'] ?? null;
				if ( is_callable( $pre ) ) {
					$pre( false, $archive_path, null, $extra );
				}
				if ( null !== RAN_WP_Branch_Updater_ThemeEntrypointState::$set_net_allow ) {
					WP_Theme::$network_allowed['demo'] = RAN_WP_Branch_Updater_ThemeEntrypointState::$set_net_allow;
				}
				if ( RAN_WP_Branch_Updater_ThemeEntrypointState::$fail_exec ) {
					return new WP_Error( 'copy_failed', 'simulated upgrader failure' );
				}
				RAN_WP_Branch_Updater_ThemeEntrypointState::$disk_themes['demo'] = RAN_WP_Branch_Updater_ThemeEntrypointState::$next_version;
				$complete = RAN_WP_Branch_Updater_ThemeEntrypointState::$actions['upgrader_process_complete'] ?? null;
				if ( is_callable( $complete ) ) {
					$complete( new stdClass(), $extra );
				}
				return true;
			}
		),
		$root . '/.maintenance',
		static fn ( BranchTarget $target ): string => $root . '/themes/' . $target->slug
	);

	// 1. 3-arg deploy_theme() update with default staging dir + active parent template + style.css path inside theme root.
	$seen = null;
	RAN_WP_Branch_Updater_ThemeEntrypointState::reset( $root . '/themes', $root . '/tmp/' );
	RAN_WP_Branch_Updater_ThemeEntrypointState::$disk_themes['demo'] = '1.0.0';
	RAN_WP_Branch_Updater_ThemeEntrypointState::$template            = 'demo';
	RAN_WP_Branch_Updater_ThemeEntrypointState::$next_version        = '2.0.0';
	$lock = new RAN_WP_Branch_Updater_ThemeEntrypointLock();
	$res  = $runner->deploy_theme( 'demo', 'ref-2', $copy_zip( $zip_v2, $seen ), new BranchDeploymentOptions( subdirectory: 'demo', lock: $lock ) );
	$assert(
		Outcome::DEPLOYED === $res['outcome'] && null === $res['reason'] && ! $res['cleanup_failed']
			&& '2.0.0' === RAN_WP_Branch_Updater_ThemeEntrypointState::theme_version( 'demo' ) && 1 === $lock->calls
			&& is_string( $seen ) && 1 === preg_match( '/\A' . preg_quote( realpath( $root . '/tmp' ) . DIRECTORY_SEPARATOR . 'ran-branch-updater-', '/' ) . '[0-9a-f]{32}' . preg_quote( DIRECTORY_SEPARATOR, '/' ) . '/', $seen ) && ! is_dir( dirname( $seen ) ),
		'3-arg deploy_theme() update uses default staging dir, preserves parent active state, and deploys v2.0.0'
	);

	$style_css = $root . '/themes/demo/style.css';
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Create style.css fixture inside theme root.
	file_put_contents( $style_css, "/* Theme Name: Demo */\n" );
	$res = $runner->deploy_theme( $style_css, 'ref-style', $copy_zip( $zip_v2 ), new BranchDeploymentOptions( subdirectory: 'demo', lock: new RAN_WP_Branch_Updater_ThemeEntrypointLock() ) );
	$assert( Outcome::DEPLOYED === $res['outcome'], 'absolute style.css strictly inside theme root normalizes to slug' );

	RAN_WP_Branch_Updater_ThemeEntrypointState::$theme_root = '';
	$res = $runner->deploy_theme( $style_css, 'ref-fallback', $copy_zip( $zip_v2 ), new BranchDeploymentOptions( subdirectory: 'demo', lock: new RAN_WP_Branch_Updater_ThemeEntrypointLock() ) );
	$assert( Outcome::DEPLOYED === $res['outcome'], 'absolute style.css falls back to WP_CONTENT_DIR/themes when get_theme_root() is empty' );
	// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove installed theme fixture before fresh install proofs.
	unlink( $style_css ) && rmdir( $root . '/themes/demo' );

	// 2. deploy_theme() install (stays inactive, preserves expected_identifier).
	RAN_WP_Branch_Updater_ThemeEntrypointState::reset( $root . '/themes', $root . '/tmp' );
	$res = $runner->deploy_theme( 'demo', 'ref-1', $copy_zip( $zip_v1 ), new BranchDeploymentOptions( operation: 'install', subdirectory: 'demo', lock: new RAN_WP_Branch_Updater_ThemeEntrypointLock() ) );
	$assert( Outcome::DEPLOYED === $res['outcome'] && 'default-theme' === get_stylesheet(), 'deploy_theme() install stays inactive' );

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
		$throws_invalid( $call, $label );
	}

	// 4. Missing installed theme refused on update (pre-lock and disappearing before locked).
	RAN_WP_Branch_Updater_ThemeEntrypointState::reset( $root . '/themes', $root . '/tmp' );
	$dl   = false;
	$lock = new RAN_WP_Branch_Updater_ThemeEntrypointLock();
	$res  = $runner->deploy_theme(
		'demo',
		'ref',
		static function () use ( &$dl ): void {
			$dl = true;
		},
		new BranchDeploymentOptions( lock: $lock )
	);
	$assert( Outcome::POLICY_BLOCKED === $res['outcome'] && FailureReason::BASELINE_UNREADABLE === $res['reason'] && ! $dl && 0 === $lock->calls && 0 === RAN_WP_Branch_Updater_ThemeEntrypointState::$executes, 'missing theme update refused before download, lock, or Core' );

	RAN_WP_Branch_Updater_ThemeEntrypointState::$disk_themes['demo'] = '1.0.0';
	$vanish_lock = new RAN_WP_Branch_Updater_ThemeEntrypointLock(
		null,
		static function (): void {
			RAN_WP_Branch_Updater_ThemeEntrypointState::$disk_themes = array();
		}
	);
	$res         = $runner->deploy_theme( 'demo', 'ref-2', $copy_zip( $zip_v2 ), new BranchDeploymentOptions( subdirectory: 'demo', lock: $vanish_lock ) );
	$assert( Outcome::POLICY_BLOCKED === $res['outcome'] && FailureReason::BASELINE_UNREADABLE === $res['reason'] && 0 === RAN_WP_Branch_Updater_ThemeEntrypointState::$executes, 'theme update refused when disappearing before locked phase' );

	// 5. Stale pre-lock theme cache is refreshed with clear_update_cache=false before downgrade check.
	RAN_WP_Branch_Updater_ThemeEntrypointState::reset( $root . '/themes', $root . '/tmp' );
	WP_Theme::$themes = array( 'demo' => '1.0.0' );
	RAN_WP_Branch_Updater_ThemeEntrypointState::$disk_themes['demo'] = '9.0.0';
	$lock = new RAN_WP_Branch_Updater_ThemeEntrypointLock();
	$res  = $runner->deploy_theme( 'demo', 'ref-2', $copy_zip( $zip_v2 ), new BranchDeploymentOptions( subdirectory: 'demo', lock: $lock ) );
	$assert( Outcome::DOWNGRADE_BLOCKED === $res['outcome'] && 0 === $lock->calls && 1 === RAN_WP_Branch_Updater_ThemeEntrypointState::$cache_clears, 'stale pre-lock theme cache is refreshed before downgrade check' );

	// 6. Multisite support, allowedthemes continuity (success, failure rollback, asymmetric/legacy custom hosts), ms_is_switched() refusal, policy, and DISALLOW_FILE_MODS.
	RAN_WP_Branch_Updater_ThemeEntrypointState::reset( $root . '/themes', $root . '/tmp' );
	RAN_WP_Branch_Updater_ThemeEntrypointState::$multisite = true;
	WP_Theme::$network_allowed['demo']                     = true;
	$res = $runner->deploy_theme( 'demo', 'ref-ms-stale', $copy_zip( $zip_v1 ), new BranchDeploymentOptions( operation: 'install', subdirectory: 'demo', lock: new RAN_WP_Branch_Updater_ThemeEntrypointLock() ) );
	$assert( Outcome::DEPLOYED === $res['outcome'], 'multisite fresh theme install preserves pre-existing stale allowedthemes without false-positive ACTIVATION_STATE_CHANGED' );

	RAN_WP_Branch_Updater_ThemeEntrypointState::reset( $root . '/themes', $root . '/tmp' );
	RAN_WP_Branch_Updater_ThemeEntrypointState::$multisite     = true;
	RAN_WP_Branch_Updater_ThemeEntrypointState::$set_net_allow = true;
	$res = $runner->deploy_theme( 'demo', 'ref-ms-new-allow', $copy_zip( $zip_v1 ), new BranchDeploymentOptions( operation: 'install', subdirectory: 'demo', lock: new RAN_WP_Branch_Updater_ThemeEntrypointLock() ) );
	$assert( Outcome::ACTIVATION_STATE_CHANGED === $res['outcome'], 'multisite fresh theme install that newly enables allowedthemes returns ACTIVATION_STATE_CHANGED' );

	RAN_WP_Branch_Updater_ThemeEntrypointState::reset( $root . '/themes', $root . '/tmp' );
	RAN_WP_Branch_Updater_ThemeEntrypointState::$multisite           = true;
	RAN_WP_Branch_Updater_ThemeEntrypointState::$disk_themes['demo'] = '1.0.0';
	WP_Theme::$network_allowed['demo']                               = true;
	RAN_WP_Branch_Updater_ThemeEntrypointState::$next_version        = '2.0.0';
	$res = $runner->deploy_theme( 'demo', 'ref-ms-upd', $copy_zip( $zip_v2 ), new BranchDeploymentOptions( subdirectory: 'demo', lock: new RAN_WP_Branch_Updater_ThemeEntrypointLock() ) );
	$assert( Outcome::DEPLOYED === $res['outcome'], 'multisite network-allowed theme update preserves network_active' );

	RAN_WP_Branch_Updater_ThemeEntrypointState::reset( $root . '/themes', $root . '/tmp' );
	RAN_WP_Branch_Updater_ThemeEntrypointState::$multisite           = true;
	RAN_WP_Branch_Updater_ThemeEntrypointState::$disk_themes['demo'] = '1.0.0';
	WP_Theme::$network_allowed['demo']                               = true;
	RAN_WP_Branch_Updater_ThemeEntrypointState::$set_net_allow       = false;
	RAN_WP_Branch_Updater_ThemeEntrypointState::$next_version        = '2.0.0';
	$res = $runner->deploy_theme( 'demo', 'ref-ms-drop', $copy_zip( $zip_v2 ), new BranchDeploymentOptions( subdirectory: 'demo', lock: new RAN_WP_Branch_Updater_ThemeEntrypointLock() ) );
	$assert( Outcome::ACTIVATION_STATE_CHANGED === $res['outcome'], 'multisite theme update dropping allowedthemes returns ACTIVATION_STATE_CHANGED' );

	// Failed update where network_active changed must return RESTORATION_UNCERTAIN/BASELINE_CHANGED instead of UPGRADER_FAILED.
	RAN_WP_Branch_Updater_ThemeEntrypointState::reset( $root . '/themes', $root . '/tmp' );
	RAN_WP_Branch_Updater_ThemeEntrypointState::$multisite           = true;
	RAN_WP_Branch_Updater_ThemeEntrypointState::$disk_themes['demo'] = '1.0.0';
	WP_Theme::$network_allowed['demo']                               = true;
	RAN_WP_Branch_Updater_ThemeEntrypointState::$set_net_allow       = false;
	RAN_WP_Branch_Updater_ThemeEntrypointState::$fail_exec           = true;
	$res = $runner->deploy_theme( 'demo', 'ref-ms-fail-flip', $copy_zip( $zip_v2 ), new BranchDeploymentOptions( subdirectory: 'demo', lock: new RAN_WP_Branch_Updater_ThemeEntrypointLock() ) );
	$assert( Outcome::RESTORATION_UNCERTAIN === $res['outcome'] && FailureReason::BASELINE_CHANGED === $res['reason'], 'failed multisite update with changed network_active returns RESTORATION_UNCERTAIN/BASELINE_CHANGED' );

	RAN_WP_Branch_Updater_ThemeEntrypointState::reset( $root . '/themes', $root . '/tmp' );
	RAN_WP_Branch_Updater_ThemeEntrypointState::$multisite = true;
	RAN_WP_Branch_Updater_ThemeEntrypointState::$switched  = true;
	$assert( Outcome::POLICY_BLOCKED === $runner->deploy_theme( 'demo', 'ref', $noop )['outcome'], 'multisite switched blog context refused pre-lock' );

	// Shared custom-host helper proving defense-in-depth ms_is_switched(), legacy host omitting network_active, and fail-closed asymmetric network_active.
	$make_custom_host = static function ( \RAN\WPBranchUpdater\V1\Archive\PreparedArchive $art, callable $read, ?callable $on_lock = null ): object {
		return new class( $art, $read, $on_lock ) implements \RAN\WPBranchUpdater\V1\Contract\BranchHost {
			public Outcome|string|null $out = null;
			public int $fences              = 0;
			/** @param callable(string): (?array{identifier:string,version:string,active:bool,network_active?:bool}) $read */
			public function __construct( private \RAN\WPBranchUpdater\V1\Archive\PreparedArchive $art, private mixed $read, private mixed $on_lock ) {}
			public function acquire_archive(): \RAN\WPBranchUpdater\V1\Archive\PreparedArchive {
				return $this->art; }
			public function verify_current_head(): void {}
			public function read_target( string $phase ): ?array {
				return ( $this->read )( $phase ); }
			public function assert_mutation_allowed(): void {}
			public function adopt_managed( string $identifier ): bool {
				unset( $identifier );
				return true; }
			public function with_lock( callable $operation ): mixed {
				if ( is_callable( $this->on_lock ) ) {
					( $this->on_lock )();
				} return $operation(); }
			public function record_resolved_ref( string $ref ): void {
				unset( $ref ); }
			public function mark_mutation_started(): void {
				++$this->fences; }
			public function finish( Outcome|string $outcome, ?FailureReason $reason = null, ?string $detail = null, bool $cleanup_failed = false ): void {
				unset( $reason, $detail, $cleanup_failed );
				$this->out = $outcome; }
		};
	};
	RAN_WP_Branch_Updater_ThemeEntrypointState::reset( $root . '/themes', $root . '/tmp' );
	RAN_WP_Branch_Updater_ThemeEntrypointState::$multisite = true;
	$t_ins = new BranchTarget( 'theme', 'demo', 'install', 'demo' );
	$h_sw  = $make_custom_host(
		\RAN\WPBranchUpdater\V1\Archive\PreparedArchive::download_and_validate( 'ref-ms-sw', $copy_zip( $zip_v1 ), $t_ins, $root . '/tmp' ),
		static fn (): ?array => null,
		static function (): void {
			RAN_WP_Branch_Updater_ThemeEntrypointState::$switched = true;
		}
	);
	$assert( Outcome::POLICY_BLOCKED === $runner->run( $t_ins, $h_sw ) && 0 === $h_sw->fences && 0 === RAN_WP_Branch_Updater_ThemeEntrypointState::$executes, 'execute_locked() refuses ms_is_switched() defense-in-depth for custom BranchHost' );

	RAN_WP_Branch_Updater_ThemeEntrypointState::reset( $root . '/themes', $root . '/tmp' );
	RAN_WP_Branch_Updater_ThemeEntrypointState::$multisite = true;
	WP_Theme::$network_allowed['demo']                     = true;
	$h_leg = $make_custom_host(
		\RAN\WPBranchUpdater\V1\Archive\PreparedArchive::download_and_validate( 'ref-ms-leg', $copy_zip( $zip_v1 ), $t_ins, $root . '/tmp' ),
		static fn ( string $p ): ?array => 'installed' === $p ? array(
			'identifier' => 'demo',
			'version'    => '1.0.0',
			'active'     => false,
		) : null
	);
	$assert( Outcome::DEPLOYED === $runner->run( $t_ins, $h_leg ), 'legacy custom BranchHost omitting network_active succeeds on Multisite install with stale allowedthemes' );

	RAN_WP_Branch_Updater_ThemeEntrypointState::reset( $root . '/themes', $root . '/tmp' );
	RAN_WP_Branch_Updater_ThemeEntrypointState::$multisite = true;
	$t_upd = new BranchTarget( 'theme', 'demo', 'update', 'demo', 'demo' );
	$h_asy = $make_custom_host(
		\RAN\WPBranchUpdater\V1\Archive\PreparedArchive::download_and_validate( 'ref-ms-asy', $copy_zip( $zip_v2 ), $t_upd, $root . '/tmp' ),
		static fn ( string $p ): array => 'installed' === $p ? array(
			'identifier' => 'demo',
			'version'    => '2.0.0',
			'active'     => false,
		) : array(
			'identifier'     => 'demo',
			'version'        => '1.0.0',
			'active'         => false,
			'network_active' => false,
		)
	);
	$assert( Outcome::ACTIVATION_STATE_CHANGED === $runner->run( $t_upd, $h_asy ), 'asymmetric custom BranchHost dropping network_active fails closed with ACTIVATION_STATE_CHANGED' );

	RAN_WP_Branch_Updater_ThemeEntrypointState::reset( $root . '/themes', $root . '/tmp' );
	RAN_WP_Branch_Updater_ThemeEntrypointState::$file_mods = false;
	$assert( Outcome::POLICY_BLOCKED === $runner->deploy_theme( 'demo', 'ref', $noop )['outcome'] && 'ran_branch_updater' === RAN_WP_Branch_Updater_ThemeEntrypointState::$file_mod_ctx, 'file_mod_allowed refused' );

	RAN_WP_Branch_Updater_ThemeEntrypointState::reset( $root . '/themes', $root . '/tmp' );
	$res = $runner->deploy_theme( 'demo', 'ref', $noop, new BranchDeploymentOptions( operation: 'install' ) );
	$assert( Outcome::ARCHIVE_DOWNLOAD_FAILED === $res['outcome'] && FailureReason::ZIP_INVALID === $res['reason'], 'empty download returns ARCHIVE_DOWNLOAD_FAILED + ZIP_INVALID' );

	$res = $runner->deploy_theme( 'demo', 'ref', static fn (): never => throw BranchFailure::host_outcome( 'provider_rate_limited' ), new BranchDeploymentOptions( operation: 'install' ) );
	$assert( 'provider_rate_limited' === $res['outcome'], 'host_outcome propagates cleanly' );

	$caught = null;
	try {
		$runner->deploy_theme( 'demo', 'ref', $copy_zip( $zip_v1 ), new BranchDeploymentOptions( operation: 'install', subdirectory: 'demo', lock: new RAN_WP_Branch_Updater_ThemeEntrypointLock( BranchFailure::ambiguous( FailureReason::LOCK_STORAGE ) ) ) );
	} catch ( BranchFailure $err ) {
		$caught = $err;
	}
	$assert( $caught instanceof BranchFailure && $caught->ambiguous && FailureReason::LOCK_STORAGE === $caught->reason, 'ambiguous BranchFailure escapes' );

	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- WordPress defines DISALLOW_FILE_MODS.
	define( 'DISALLOW_FILE_MODS', true );
	RAN_WP_Branch_Updater_ThemeEntrypointState::reset( $root . '/themes', $root . '/tmp' );
	$assert( Outcome::POLICY_BLOCKED === $runner->deploy_theme( 'demo', 'ref', $noop )['outcome'], 'DISALLOW_FILE_MODS refused via wp_is_file_mod_allowed' );
	RAN_WP_Branch_Updater_ThemeEntrypointState::$file_mods = true;
	$res = $runner->deploy_theme( 'demo', 'ref', $noop, new BranchDeploymentOptions( operation: 'install' ) );
	$assert( Outcome::ARCHIVE_DOWNLOAD_FAILED === $res['outcome'] && 'ran_branch_updater' === RAN_WP_Branch_Updater_ThemeEntrypointState::$file_mod_ctx, 'wp_is_file_mod_allowed(ran_branch_updater) can override DISALLOW_FILE_MODS' );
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

echo "PASS 1.0 runner deploy_theme() entrypoint, containment, cache refresh, missing-target, and policy proofs\n";
