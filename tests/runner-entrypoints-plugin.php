<?php
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Standalone process-local variables never enter WordPress runtime; declarations remain checked.
declare(strict_types=1);

require dirname( __DIR__ ) . '/vendor/autoload.php';
require_once __DIR__ . '/Support/WordPressErrorStub.php';

use RAN\WPBranchUpdater\V1\Runtime\BranchDeploymentOptions;
use RAN\WPBranchUpdater\V1\Runtime\BranchDeploymentRunner;
use RAN\WPBranchUpdater\V1\Runtime\BranchFailure;
use RAN\WPBranchUpdater\V1\Runtime\BranchTarget;
use RAN\WPBranchUpdater\V1\Runtime\FailureReason;
use RAN\WPBranchUpdater\V1\Runtime\Outcome;
use RAN\WPBranchUpdater\V1\WordPress\WordPressCorePackageExecutor;
use RAN\WPBranchUpdater\V1\WordPress\WordPressUpdaterLock;

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Standalone plugin entrypoint state holder.
final class RAN_WP_Branch_Updater_PluginEntrypointState {
	/** @var array<string,callable> */
	public static array $filters = array();
	/** @var array<string,callable> */
	public static array $actions = array();
	/** @var array<string,array<string,string>> */
	public static array $cached_plugins = array();
	/** @var array<string,array<string,string>> */
	public static array $disk_plugins = array();
	/** @var list<string> */
	public static array $active_plugins = array();
	/** @var list<string> */
	public static array $network_active = array();
	public static string $temp_dir      = '';
	public static bool $multisite       = false;
	public static bool $switched        = false;
	public static ?bool $file_mods      = null;
	public static ?string $file_mod_ctx = null;
	public static int $cache_clears     = 0;
	public static int $executes         = 0;
	public static bool $activate        = false;
	public static ?bool $set_net_active = null;
	public static string $next_version  = '1.0.0';
	public static string $next_file     = 'demo/demo.php';

	public static function plugin_version( string $file ): ?string {
		return self::$disk_plugins[ $file ]['Version'] ?? null;
	}

	public static function reset( string $temp_dir ): void {
		self::$filters        = array();
		self::$actions        = array();
		self::$cached_plugins = array();
		self::$disk_plugins   = array();
		self::$active_plugins = array();
		self::$network_active = array();
		self::$temp_dir       = $temp_dir;
		self::$multisite      = false;
		self::$switched       = false;
		self::$file_mods      = null;
		self::$file_mod_ctx   = null;
		self::$cache_clears   = 0;
		self::$executes       = 0;
		self::$activate       = false;
		self::$set_net_active = null;
		self::$next_version   = '1.0.0';
		self::$next_file      = 'demo/demo.php';
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Lock double for plugin entrypoint proof.
final class RAN_WP_Branch_Updater_PluginEntrypointLock extends WordPressUpdaterLock {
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
	RAN_WP_Branch_Updater_PluginEntrypointState::$filters[ $hook_name ] = $callback;
	return true;
}
// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound, Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- WordPress hook stubs.
function remove_filter( string $hook_name, callable $callback, int $priority = 10 ): bool {
	unset( RAN_WP_Branch_Updater_PluginEntrypointState::$filters[ $hook_name ] );
	return true;
}
// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound, Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- WordPress hook stubs.
function add_action( string $hook_name, callable $callback, int $priority = 10, int $accepted_args = 1 ): bool {
	RAN_WP_Branch_Updater_PluginEntrypointState::$actions[ $hook_name ] = $callback;
	return true;
}
// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound, Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- WordPress hook stubs.
function remove_action( string $hook_name, callable $callback, int $priority = 10 ): bool {
	unset( RAN_WP_Branch_Updater_PluginEntrypointState::$actions[ $hook_name ] );
	return true;
}
/** @param callable|string|array<int,mixed>|false $callback */
// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound, Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- WordPress hook stubs.
function has_action( string $hook_name, callable|string|array|false $callback = false ): int|false {
	return isset( RAN_WP_Branch_Updater_PluginEntrypointState::$actions[ $hook_name ] ) ? 10 : false;
}
// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress policy stubs.
function is_multisite(): bool {
	return RAN_WP_Branch_Updater_PluginEntrypointState::$multisite;
}
// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress policy stubs.
function ms_is_switched(): bool {
	return RAN_WP_Branch_Updater_PluginEntrypointState::$switched;
}
// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress policy stubs.
function wp_is_file_mod_allowed( string $context ): bool {
	RAN_WP_Branch_Updater_PluginEntrypointState::$file_mod_ctx = $context;
	if ( null !== RAN_WP_Branch_Updater_PluginEntrypointState::$file_mods ) {
		return RAN_WP_Branch_Updater_PluginEntrypointState::$file_mods;
	}
	return ! ( defined( 'DISALLOW_FILE_MODS' ) && (bool) constant( 'DISALLOW_FILE_MODS' ) );
}
// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress filesystem stub.
function get_filesystem_method(): string {
	return 'direct';
}
// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress temp-dir stub.
function get_temp_dir(): string {
	return RAN_WP_Branch_Updater_PluginEntrypointState::$temp_dir;
}
/** @return array<string,array<string,string>> */
// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound, Generic.CodeAnalysis.UnusedFunctionParameter.Found -- WordPress plugin registry stub.
function get_plugins( string $plugin_folder = '' ): array {
	return RAN_WP_Branch_Updater_PluginEntrypointState::$cached_plugins;
}
// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress active-plugin stub.
function is_plugin_active( string $plugin ): bool {
	return in_array( $plugin, RAN_WP_Branch_Updater_PluginEntrypointState::$active_plugins, true )
		|| is_plugin_active_for_network( $plugin );
}
// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress network-active-plugin stub.
function is_plugin_active_for_network( string $plugin ): bool {
	return RAN_WP_Branch_Updater_PluginEntrypointState::$multisite
		&& in_array( $plugin, RAN_WP_Branch_Updater_PluginEntrypointState::$network_active, true );
}
// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress plugin cache stub.
function wp_clean_plugins_cache( bool $clear_update_cache = true ): void {
	if ( ! $clear_update_cache ) {
		++RAN_WP_Branch_Updater_PluginEntrypointState::$cache_clears;
		RAN_WP_Branch_Updater_PluginEntrypointState::$cached_plugins = RAN_WP_Branch_Updater_PluginEntrypointState::$disk_plugins;
	}
}

$assert = static function ( bool $actual, string $message ): void {
	if ( ! $actual ) {
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- CLI assertion diagnostics are not HTML.
		throw new RuntimeException( 'FAIL: ' . $message );
	}
};

$tmp  = realpath( sys_get_temp_dir() );
$root = ( is_string( $tmp ) ? $tmp : sys_get_temp_dir() ) . '/ran-branch-entrypoints-plugin-' . bin2hex( random_bytes( 4 ) );
foreach ( array( '/tmp', '/plugins/demo', '/plugins-demo', '/outside' ) as $dir ) {
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create isolated test directories.
	mkdir( $root . $dir, 0700, true );
}
// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Create outside target for symlink escape containment check.
file_put_contents( $root . '/outside/demo.php', "<?php\n" );
symlink( $root . '/outside', $root . '/plugins/linked' );
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- WordPress defines WP_PLUGIN_DIR.
define( 'WP_PLUGIN_DIR', $root . '/plugins' );

$make_zip       = static function ( string $name, string $entry, string $contents ) use ( $root ): string {
	$path = $root . '/' . $name . '.zip';
	$zip  = new ZipArchive();
	$zip->open( $path, ZipArchive::CREATE | ZipArchive::OVERWRITE );
	$zip->addFromString( $entry, $contents );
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
	$zip_v1 = $make_zip( 'p1', 'repository/demo/demo.php', "<?php\n/*\nPlugin Name: Demo\nVersion: 1.0.0\n*/\n" );
	$zip_v2 = $make_zip( 'p2', 'repository/demo/demo.php', "<?php\n/*\nPlugin Name: Demo\nVersion: 2.0.0\n*/\n" );
	$runner = new BranchDeploymentRunner(
		new WordPressCorePackageExecutor(
			static function ( string $action, string $type, string $archive_path, ?object $offer ): mixed {
				unset( $offer );
				++RAN_WP_Branch_Updater_PluginEntrypointState::$executes;
				$extra = array(
					'type'   => $type,
					'action' => $action,
				);
				if ( 'update' === $action ) {
					$extra['plugin'] = RAN_WP_Branch_Updater_PluginEntrypointState::$next_file;
				}
				$pre = RAN_WP_Branch_Updater_PluginEntrypointState::$filters['upgrader_pre_download'] ?? null;
				if ( is_callable( $pre ) ) {
					$pre( false, $archive_path, null, $extra );
				}
				RAN_WP_Branch_Updater_PluginEntrypointState::$disk_plugins[ RAN_WP_Branch_Updater_PluginEntrypointState::$next_file ] = array( 'Version' => RAN_WP_Branch_Updater_PluginEntrypointState::$next_version );
				if ( RAN_WP_Branch_Updater_PluginEntrypointState::$activate ) {
					RAN_WP_Branch_Updater_PluginEntrypointState::$active_plugins[] = RAN_WP_Branch_Updater_PluginEntrypointState::$next_file;
				}
				if ( true === RAN_WP_Branch_Updater_PluginEntrypointState::$set_net_active ) {
					RAN_WP_Branch_Updater_PluginEntrypointState::$network_active[] = RAN_WP_Branch_Updater_PluginEntrypointState::$next_file;
				} elseif ( false === RAN_WP_Branch_Updater_PluginEntrypointState::$set_net_active ) {
					RAN_WP_Branch_Updater_PluginEntrypointState::$network_active = array_values(
						array_filter(
							RAN_WP_Branch_Updater_PluginEntrypointState::$network_active,
							static fn ( string $entry ): bool => RAN_WP_Branch_Updater_PluginEntrypointState::$next_file !== $entry
						)
					);
				}
				$complete = RAN_WP_Branch_Updater_PluginEntrypointState::$actions['upgrader_process_complete'] ?? null;
				if ( is_callable( $complete ) ) {
					$complete( new stdClass(), $extra );
				}
				return true;
			}
		),
		$root . '/.maintenance',
		static fn ( BranchTarget $target ): string => $root . '/plugins/' . $target->slug
	);

	// 1. 3-arg deploy_plugin() update with default staging dir + active state preservation + absolute WP_PLUGIN_DIR path.
	$seen = null;
	RAN_WP_Branch_Updater_PluginEntrypointState::reset( $root . '/tmp/' );
	RAN_WP_Branch_Updater_PluginEntrypointState::$disk_plugins['demo/demo.php'] = array( 'Version' => '1.0.0' );
	RAN_WP_Branch_Updater_PluginEntrypointState::$active_plugins                = array( 'demo/demo.php' );
	RAN_WP_Branch_Updater_PluginEntrypointState::$next_version                  = '2.0.0';
	$lock = new RAN_WP_Branch_Updater_PluginEntrypointLock();
	$res  = $runner->deploy_plugin( 'demo/demo.php', 'ref-2', $copy_zip( $zip_v2, $seen ), new BranchDeploymentOptions( subdirectory: 'demo', lock: $lock ) );
	$assert(
		Outcome::DEPLOYED === $res['outcome'] && null === $res['reason'] && ! $res['cleanup_failed']
			&& '2.0.0' === RAN_WP_Branch_Updater_PluginEntrypointState::plugin_version( 'demo/demo.php' )
			&& is_plugin_active( 'demo/demo.php' ) && 1 === $lock->calls
			&& is_string( $seen ) && 1 === preg_match( '/\A' . preg_quote( realpath( $root . '/tmp' ) . DIRECTORY_SEPARATOR . 'ran-branch-updater-', '/' ) . '[0-9a-f]{32}' . preg_quote( DIRECTORY_SEPARATOR, '/' ) . '/', $seen ) && ! is_dir( dirname( $seen ) ),
		'3-arg deploy_plugin() update uses default staging dir, preserves active state, and deploys v2.0.0'
	);

	$abs_file = $root . '/plugins/demo/demo.php';
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Create fixture file inside WP_PLUGIN_DIR.
	file_put_contents( $abs_file, "<?php\n" );
	RAN_WP_Branch_Updater_PluginEntrypointState::$next_version = '2.0.0';
	$res = $runner->deploy_plugin( $abs_file, 'ref-abs', $copy_zip( $zip_v2 ), new BranchDeploymentOptions( subdirectory: 'demo', lock: new RAN_WP_Branch_Updater_PluginEntrypointLock() ) );
	$assert( Outcome::DEPLOYED === $res['outcome'], 'absolute WP_PLUGIN_DIR path normalizes cleanly on update' );
	// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove installed fixture folder before fresh install proofs.
	unlink( $abs_file ) && rmdir( $root . '/plugins/demo' );

	// 2. deploy_plugin() install: bare slug + slug/file.php deriving expected_identifier + stays inactive + unexpected activation.
	RAN_WP_Branch_Updater_PluginEntrypointState::reset( $root . '/tmp' );
	$res = $runner->deploy_plugin( 'demo', 'ref-1', $copy_zip( $zip_v1 ), new BranchDeploymentOptions( operation: 'install', subdirectory: 'demo', lock: new RAN_WP_Branch_Updater_PluginEntrypointLock() ) );
	$assert( Outcome::DEPLOYED === $res['outcome'] && ! is_plugin_active( 'demo/demo.php' ), 'install with bare slug stays inactive' );

	RAN_WP_Branch_Updater_PluginEntrypointState::reset( $root . '/tmp' );
	$res = $runner->deploy_plugin( 'demo/wrong.php', 'ref-1', $copy_zip( $zip_v1 ), new BranchDeploymentOptions( operation: 'install', subdirectory: 'demo', lock: new RAN_WP_Branch_Updater_PluginEntrypointLock() ) );
	$assert( Outcome::ARCHIVE_DOWNLOAD_FAILED === $res['outcome'] && FailureReason::IDENTITY_MISMATCH === $res['reason'], 'install with slug/file.php derives expected_identifier' );

	RAN_WP_Branch_Updater_PluginEntrypointState::reset( $root . '/tmp' );
	RAN_WP_Branch_Updater_PluginEntrypointState::$activate = true;
	$res = $runner->deploy_plugin( 'demo', 'ref-1', $copy_zip( $zip_v1 ), new BranchDeploymentOptions( operation: 'install', subdirectory: 'demo', lock: new RAN_WP_Branch_Updater_PluginEntrypointLock() ) );
	$assert( Outcome::ACTIVATION_STATE_CHANGED === $res['outcome'], 'unexpected activation on install is caught' );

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
		$throws_invalid( $call, $label );
	}
	// 4. Missing installed plugin refused on update (even with stale pre-lock cache), wrong mainfile while demo/old.php is active, and disappearance before lock.
	foreach ( array(
		'missing plugin'     => array(),
		'different mainfile' => array( 'demo/old.php' => array( 'Version' => '9.0.0' ) ),
	) as $label => $disk ) {
		RAN_WP_Branch_Updater_PluginEntrypointState::reset( $root . '/tmp' );
		RAN_WP_Branch_Updater_PluginEntrypointState::$cached_plugins = array( 'demo/demo.php' => array( 'Version' => '1.0.0' ) );
		RAN_WP_Branch_Updater_PluginEntrypointState::$disk_plugins   = $disk;
		RAN_WP_Branch_Updater_PluginEntrypointState::$active_plugins = array_keys( $disk );
		$dl   = false;
		$lock = new RAN_WP_Branch_Updater_PluginEntrypointLock();
		$res  = $runner->deploy_plugin(
			'demo/demo.php',
			'ref',
			static function () use ( &$dl ): void {
				$dl = true;
			},
			new BranchDeploymentOptions( lock: $lock )
		);
		$assert(
			Outcome::POLICY_BLOCKED === $res['outcome'] && FailureReason::BASELINE_UNREADABLE === $res['reason']
				&& ! $dl && 0 === $lock->calls && 0 === RAN_WP_Branch_Updater_PluginEntrypointState::$executes && 1 === RAN_WP_Branch_Updater_PluginEntrypointState::$cache_clears,
			'missing target update refused (' . $label . ') after pre-lock cache refresh before download, lock, or Core'
		);
	}
	RAN_WP_Branch_Updater_PluginEntrypointState::reset( $root . '/tmp' );
	RAN_WP_Branch_Updater_PluginEntrypointState::$disk_plugins['demo/demo.php'] = array( 'Version' => '1.0.0' );
	$vanish_lock = new RAN_WP_Branch_Updater_PluginEntrypointLock(
		null,
		static function (): void {
			RAN_WP_Branch_Updater_PluginEntrypointState::$disk_plugins = array();
		}
	);
	$res         = $runner->deploy_plugin( 'demo/demo.php', 'ref-2', $copy_zip( $zip_v2 ), new BranchDeploymentOptions( subdirectory: 'demo', lock: $vanish_lock ) );
	$assert( Outcome::POLICY_BLOCKED === $res['outcome'] && FailureReason::BASELINE_UNREADABLE === $res['reason'] && 0 === RAN_WP_Branch_Updater_PluginEntrypointState::$executes, 'update refused when plugin disappears before locked phase' );
	// 5. Stale pre-lock plugin cache is refreshed before pre-lock downgrade check.
	RAN_WP_Branch_Updater_PluginEntrypointState::reset( $root . '/tmp' );
	RAN_WP_Branch_Updater_PluginEntrypointState::$cached_plugins = array( 'demo/demo.php' => array( 'Version' => '1.0.0' ) );
	RAN_WP_Branch_Updater_PluginEntrypointState::$disk_plugins   = array( 'demo/demo.php' => array( 'Version' => '9.0.0' ) );
	$lock = new RAN_WP_Branch_Updater_PluginEntrypointLock();
	$res  = $runner->deploy_plugin( 'demo/demo.php', 'ref-2', $copy_zip( $zip_v2 ), new BranchDeploymentOptions( subdirectory: 'demo', lock: $lock ) );
	$assert( Outcome::DOWNGRADE_BLOCKED === $res['outcome'] && 0 === $lock->calls && 1 === RAN_WP_Branch_Updater_PluginEntrypointState::$cache_clears, 'stale pre-lock plugin cache is refreshed before downgrade check' );

	// 6. Multisite support, network_active continuity, ms_is_switched() refusal, policy, empty download, host_outcome, ambiguous rethrow, and >1 plugin files on install.
	RAN_WP_Branch_Updater_PluginEntrypointState::reset( $root . '/tmp' );
	RAN_WP_Branch_Updater_PluginEntrypointState::$multisite = true;
	$res = $runner->deploy_plugin( 'demo', 'ref-ms-1', $copy_zip( $zip_v1 ), new BranchDeploymentOptions( operation: 'install', subdirectory: 'demo', lock: new RAN_WP_Branch_Updater_PluginEntrypointLock() ) );
	$assert( Outcome::DEPLOYED === $res['outcome'] && ! is_plugin_active_for_network( 'demo/demo.php' ), 'multisite unswitched plugin install succeeds and stays inactive' );

	RAN_WP_Branch_Updater_PluginEntrypointState::reset( $root . '/tmp' );
	RAN_WP_Branch_Updater_PluginEntrypointState::$multisite      = true;
	RAN_WP_Branch_Updater_PluginEntrypointState::$set_net_active = true;
	$res = $runner->deploy_plugin( 'demo', 'ref-ms-net', $copy_zip( $zip_v1 ), new BranchDeploymentOptions( operation: 'install', subdirectory: 'demo', lock: new RAN_WP_Branch_Updater_PluginEntrypointLock() ) );
	$assert( Outcome::ACTIVATION_STATE_CHANGED === $res['outcome'], 'multisite plugin install ending network-active returns ACTIVATION_STATE_CHANGED' );

	RAN_WP_Branch_Updater_PluginEntrypointState::reset( $root . '/tmp' );
	RAN_WP_Branch_Updater_PluginEntrypointState::$multisite                     = true;
	RAN_WP_Branch_Updater_PluginEntrypointState::$disk_plugins['demo/demo.php'] = array( 'Version' => '1.0.0' );
	RAN_WP_Branch_Updater_PluginEntrypointState::$network_active                = array( 'demo/demo.php' );
	RAN_WP_Branch_Updater_PluginEntrypointState::$next_version                  = '2.0.0';
	$res = $runner->deploy_plugin( 'demo/demo.php', 'ref-ms-2', $copy_zip( $zip_v2 ), new BranchDeploymentOptions( subdirectory: 'demo', lock: new RAN_WP_Branch_Updater_PluginEntrypointLock() ) );
	$assert( Outcome::DEPLOYED === $res['outcome'] && is_plugin_active_for_network( 'demo/demo.php' ), 'multisite network-active plugin update preserves network_active' );

	RAN_WP_Branch_Updater_PluginEntrypointState::reset( $root . '/tmp' );
	RAN_WP_Branch_Updater_PluginEntrypointState::$multisite                     = true;
	RAN_WP_Branch_Updater_PluginEntrypointState::$disk_plugins['demo/demo.php'] = array( 'Version' => '1.0.0' );
	RAN_WP_Branch_Updater_PluginEntrypointState::$active_plugins                = array( 'demo/demo.php' );
	RAN_WP_Branch_Updater_PluginEntrypointState::$network_active                = array( 'demo/demo.php' );
	RAN_WP_Branch_Updater_PluginEntrypointState::$set_net_active                = false;
	RAN_WP_Branch_Updater_PluginEntrypointState::$next_version                  = '2.0.0';
	$res = $runner->deploy_plugin( 'demo/demo.php', 'ref-ms-flip', $copy_zip( $zip_v2 ), new BranchDeploymentOptions( subdirectory: 'demo', lock: new RAN_WP_Branch_Updater_PluginEntrypointLock() ) );
	$assert( Outcome::ACTIVATION_STATE_CHANGED === $res['outcome'], 'multisite plugin update dropping network_active while staying blog-active returns ACTIVATION_STATE_CHANGED' );

	RAN_WP_Branch_Updater_PluginEntrypointState::reset( $root . '/tmp' );
	RAN_WP_Branch_Updater_PluginEntrypointState::$multisite = true;
	RAN_WP_Branch_Updater_PluginEntrypointState::$switched  = true;
	$assert( Outcome::POLICY_BLOCKED === $runner->deploy_plugin( 'demo/demo.php', 'ref', $noop )['outcome'], 'multisite switched blog context refused pre-lock' );
	RAN_WP_Branch_Updater_PluginEntrypointState::reset( $root . '/tmp' );
	RAN_WP_Branch_Updater_PluginEntrypointState::$file_mods = false;
	$assert( Outcome::POLICY_BLOCKED === $runner->deploy_plugin( 'demo/demo.php', 'ref', $noop )['outcome'] && 'ran_branch_updater' === RAN_WP_Branch_Updater_PluginEntrypointState::$file_mod_ctx, 'file_mod_allowed refused' );
	RAN_WP_Branch_Updater_PluginEntrypointState::reset( $root . '/tmp' );
	$res = $runner->deploy_plugin( 'demo', 'ref', $noop, new BranchDeploymentOptions( operation: 'install' ) );
	$assert( Outcome::ARCHIVE_DOWNLOAD_FAILED === $res['outcome'] && FailureReason::ZIP_INVALID === $res['reason'], 'empty download returns ARCHIVE_DOWNLOAD_FAILED + ZIP_INVALID' );
	$res = $runner->deploy_plugin( 'demo', 'ref', static fn (): never => throw BranchFailure::host_outcome( 'provider_rate_limited', null, 'http_429' ), new BranchDeploymentOptions( operation: 'install' ) );
	$assert( 'provider_rate_limited' === $res['outcome'] && 'http_429' === $res['detail'], 'host_outcome propagates cleanly' );
	$caught = null;
	try {
		$runner->deploy_plugin( 'demo', 'ref', $copy_zip( $zip_v1 ), new BranchDeploymentOptions( operation: 'install', subdirectory: 'demo', lock: new RAN_WP_Branch_Updater_PluginEntrypointLock( BranchFailure::ambiguous( FailureReason::LOCK_STORAGE ) ) ) );
	} catch ( BranchFailure $err ) {
		$caught = $err;
	}
	$assert( $caught instanceof BranchFailure && $caught->ambiguous && FailureReason::LOCK_STORAGE === $caught->reason, 'ambiguous BranchFailure escapes' );
	RAN_WP_Branch_Updater_PluginEntrypointState::reset( $root . '/tmp' );
	RAN_WP_Branch_Updater_PluginEntrypointState::$disk_plugins = array(
		'demo/a.php' => array( 'Version' => '1.0.0' ),
		'demo/b.php' => array( 'Version' => '1.0.0' ),
	);
	$res = $runner->deploy_plugin( 'demo', 'ref', $noop, new BranchDeploymentOptions( operation: 'install', expected_identifier: 'demo/a.php' ) );
	$assert( Outcome::POLICY_BLOCKED === $res['outcome'] && FailureReason::MULTIPLE_PLUGINS === $res['reason'], '>1 plugin files in target folder fail closed on install' );
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- WordPress defines DISALLOW_FILE_MODS.
	define( 'DISALLOW_FILE_MODS', true );
	RAN_WP_Branch_Updater_PluginEntrypointState::reset( $root . '/tmp' );
	$assert( Outcome::POLICY_BLOCKED === $runner->deploy_plugin( 'demo/demo.php', 'ref', $noop )['outcome'], 'DISALLOW_FILE_MODS refused via wp_is_file_mod_allowed' );
	RAN_WP_Branch_Updater_PluginEntrypointState::$file_mods = true;
	$res = $runner->deploy_plugin( 'demo', 'ref', $noop, new BranchDeploymentOptions( operation: 'install' ) );
	$assert( Outcome::ARCHIVE_DOWNLOAD_FAILED === $res['outcome'] && 'ran_branch_updater' === RAN_WP_Branch_Updater_PluginEntrypointState::$file_mod_ctx, 'wp_is_file_mod_allowed(ran_branch_updater) can override DISALLOW_FILE_MODS' );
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

echo "PASS 1.0 runner deploy_plugin() entrypoint, containment, cache refresh, missing-target, and policy proofs\n";
