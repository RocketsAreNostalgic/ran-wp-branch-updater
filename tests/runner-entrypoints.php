<?php
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Standalone process-local variables never enter WordPress runtime; declarations remain checked.
declare(strict_types=1);

require dirname( __DIR__ ) . '/vendor/autoload.php';
require_once __DIR__ . '/Support/WordPressErrorStub.php';
require_once __DIR__ . '/Support/WordPressThemeStub.php';

use RAN\WPBranchUpdater\V1\Runtime\BranchDeploymentRunner;
use RAN\WPBranchUpdater\V1\Runtime\BranchFailure;
use RAN\WPBranchUpdater\V1\Runtime\BranchTarget;
use RAN\WPBranchUpdater\V1\Runtime\FailureReason;
use RAN\WPBranchUpdater\V1\Runtime\Outcome;
use RAN\WPBranchUpdater\V1\WordPress\WordPressCorePackageExecutor;
use RAN\WPBranchUpdater\V1\WordPress\WordPressUpdaterLock;

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Standalone entrypoint proof shares minimal WordPress state and lock double.
final class RAN_WP_Branch_Updater_EntrypointState {
	/** @var array<string,callable> */
	public static array $filters = array();
	/** @var array<string,callable> */
	public static array $actions = array();
	/** @var array<string,array<string,string>> */
	public static array $installed_plugins = array();
	/** @var list<string> */
	public static array $active_plugins    = array();
	public static string $stylesheet       = 'default-theme';
	public static string $template         = 'default-theme';
	public static bool $multisite          = false;
	public static bool $file_mods_allowed  = true;
	public static ?string $file_mod_ctx    = null;
	public static int $plugin_cache_clears = 0;
	public static int $theme_cache_clears  = 0;
	public static int $executes            = 0;
	public static bool $activate_on_core   = false;
	public static string $next_version     = '1.2.3';
	public static string $next_plugin_file = 'demo/demo.php';

	public static function plugin_version( string $file ): ?string {
		return self::$installed_plugins[ $file ]['Version'] ?? null;
	}

	public static function theme_version( string $slug ): ?string {
		return WP_Theme::$themes[ $slug ] ?? null;
	}

	public static function reset(): void {
		self::$filters             = array();
		self::$actions             = array();
		self::$installed_plugins   = array();
		self::$active_plugins      = array();
		WP_Theme::$themes          = array();
		self::$stylesheet          = 'default-theme';
		self::$template            = 'default-theme';
		self::$multisite           = false;
		self::$file_mods_allowed   = true;
		self::$file_mod_ctx        = null;
		self::$plugin_cache_clears = 0;
		self::$theme_cache_clears  = 0;
		self::$executes            = 0;
		self::$activate_on_core    = false;
		self::$next_version        = '1.2.3';
		self::$next_plugin_file    = 'demo/demo.php';
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Lock double for entrypoint proof.
final class RAN_WP_Branch_Updater_EntrypointLock extends WordPressUpdaterLock {
	public int $calls = 0;

	public function __construct( private ?Throwable $failure = null ) {}

	public function run( callable $operation ): mixed {
		++$this->calls;
		if ( null !== $this->failure ) {
			throw $this->failure;
		}
		return $operation();
	}
}

// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound, Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- WordPress hook stubs for standalone entrypoint proof.
function add_filter( string $hook_name, callable $callback, int $priority = 10, int $accepted_args = 1 ): bool {
	RAN_WP_Branch_Updater_EntrypointState::$filters[ $hook_name ] = $callback;
	return true;
}

// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound, Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- WordPress hook stubs for standalone entrypoint proof.
function remove_filter( string $hook_name, callable $callback, int $priority = 10 ): bool {
	unset( RAN_WP_Branch_Updater_EntrypointState::$filters[ $hook_name ] );
	return true;
}

// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound, Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- WordPress hook stubs for standalone entrypoint proof.
function add_action( string $hook_name, callable $callback, int $priority = 10, int $accepted_args = 1 ): bool {
	RAN_WP_Branch_Updater_EntrypointState::$actions[ $hook_name ] = $callback;
	return true;
}

// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound, Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- WordPress hook stubs for standalone entrypoint proof.
function remove_action( string $hook_name, callable $callback, int $priority = 10 ): bool {
	unset( RAN_WP_Branch_Updater_EntrypointState::$actions[ $hook_name ] );
	return true;
}

/** @param callable|string|array<int,mixed>|false $callback */
// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound, Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- WordPress hook stubs for standalone entrypoint proof.
function has_action( string $hook_name, callable|string|array|false $callback = false ): int|false {
	return isset( RAN_WP_Branch_Updater_EntrypointState::$actions[ $hook_name ] ) ? 10 : false;
}

// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress multisite stub for standalone entrypoint proof.
function is_multisite(): bool {
	return RAN_WP_Branch_Updater_EntrypointState::$multisite;
}

// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress file-mod policy stub for standalone entrypoint proof.
function wp_is_file_mod_allowed( string $context ): bool {
	RAN_WP_Branch_Updater_EntrypointState::$file_mod_ctx = $context;
	return RAN_WP_Branch_Updater_EntrypointState::$file_mods_allowed;
}

/** @return array<string,array<string,string>> */
// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound, Generic.CodeAnalysis.UnusedFunctionParameter.Found -- WordPress plugin registry stub for standalone entrypoint proof.
function get_plugins( string $plugin_folder = '' ): array {
	return RAN_WP_Branch_Updater_EntrypointState::$installed_plugins;
}

// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress active-plugin stub for standalone entrypoint proof.
function is_plugin_active( string $plugin ): bool {
	return in_array( $plugin, RAN_WP_Branch_Updater_EntrypointState::$active_plugins, true );
}

// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress plugin cache stub for standalone entrypoint proof.
function wp_clean_plugins_cache( bool $clear_update_cache = true ): void {
	if ( ! $clear_update_cache ) {
		++RAN_WP_Branch_Updater_EntrypointState::$plugin_cache_clears;
	}
}

// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress theme stub for standalone entrypoint proof.
function wp_get_theme( string $stylesheet = '' ): WP_Theme {
	return new WP_Theme( $stylesheet );
}

// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress theme stylesheet stub for standalone entrypoint proof.
function get_stylesheet(): string {
	return RAN_WP_Branch_Updater_EntrypointState::$stylesheet;
}

// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress theme template stub for standalone entrypoint proof.
function get_template(): string {
	return RAN_WP_Branch_Updater_EntrypointState::$template;
}

// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress theme cache stub for standalone entrypoint proof.
function wp_clean_themes_cache( bool $clear_update_cache = true ): void {
	if ( ! $clear_update_cache ) {
		++RAN_WP_Branch_Updater_EntrypointState::$theme_cache_clears;
	}
}

// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound, Generic.CodeAnalysis.UnusedFunctionParameter.Found -- WordPress theme root stub for standalone entrypoint proof.
function get_theme_root( string $stylesheet_or_template = '' ): string {
	return defined( 'WP_PLUGIN_DIR' ) ? dirname( WP_PLUGIN_DIR ) . '/themes' : '';
}

$assert = static function ( bool $actual, string $message ): void {
	if ( ! $actual ) {
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- CLI assertion diagnostics are not HTML; preserve the actual failing fixture detail.
		throw new RuntimeException( 'FAIL: ' . $message );
	}
};

$root = __DIR__ . '/build/runner-entrypoints-' . bin2hex( random_bytes( 4 ) );
// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create isolated staging directory.
mkdir( $root . '/custody', 0700, true );
// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create isolated plugins directory.
mkdir( $root . '/plugins', 0700, true );
// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create isolated themes directory.
mkdir( $root . '/themes', 0700, true );
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- WordPress defines WP_PLUGIN_DIR.
define( 'WP_PLUGIN_DIR', $root . '/plugins' );

$make_zip = static function ( string $name, array $entries ) use ( $root ): string {
	$path = $root . '/' . $name . '.zip';
	$zip  = new ZipArchive();
	if ( true !== $zip->open( $path, ZipArchive::CREATE | ZipArchive::OVERWRITE ) ) {
		throw new RuntimeException( 'Cannot create fixture ZIP.' );
	}
	foreach ( $entries as $entry => $content ) {
		$zip->addFromString( $entry, $content );
	}
	$zip->close();
	return $path;
};

try {
	$plugin_zip_v1 = $make_zip( 'plugin-v1', array( 'repository/demo/demo.php' => "<?php\n/*\nPlugin Name: Demo\nVersion: 1.0.0\n*/\n" ) );
	$plugin_zip_v2 = $make_zip( 'plugin-v2', array( 'repository/demo/demo.php' => "<?php\n/*\nPlugin Name: Demo\nVersion: 2.0.0\n*/\n" ) );
	$theme_zip_v1  = $make_zip( 'theme-v1', array( 'repository/demo/style.css' => "/*\nTheme Name: Demo\nVersion: 1.0.0\n*/\n" ) );
	$theme_zip_v2  = $make_zip( 'theme-v2', array( 'repository/demo/style.css' => "/*\nTheme Name: Demo\nVersion: 2.0.0\n*/\n" ) );

	$copy_zip = static function ( string $source ): Closure {
		return static function ( string $destination, int $maximum_bytes ) use ( $source ): void {
			unset( $maximum_bytes );
			copy( $source, $destination );
		};
	};

	$executor = new WordPressCorePackageExecutor(
		static function ( string $action, string $type, string $archive_path, ?object $offer ): mixed {
			unset( $offer );
			++RAN_WP_Branch_Updater_EntrypointState::$executes;
			$extra = array(
				'type'   => $type,
				'action' => $action,
			);
			if ( 'update' === $action ) {
				$extra[ $type ] = 'plugin' === $type ? RAN_WP_Branch_Updater_EntrypointState::$next_plugin_file : 'demo';
			}
			$pre = RAN_WP_Branch_Updater_EntrypointState::$filters['upgrader_pre_download'] ?? null;
			if ( is_callable( $pre ) ) {
				$pre( false, $archive_path, null, $extra );
			}
			if ( 'plugin' === $type ) {
				RAN_WP_Branch_Updater_EntrypointState::$installed_plugins[ RAN_WP_Branch_Updater_EntrypointState::$next_plugin_file ] = array(
					'Version' => RAN_WP_Branch_Updater_EntrypointState::$next_version,
				);
				if ( RAN_WP_Branch_Updater_EntrypointState::$activate_on_core ) {
					RAN_WP_Branch_Updater_EntrypointState::$active_plugins[] = RAN_WP_Branch_Updater_EntrypointState::$next_plugin_file;
				}
			} else {
				WP_Theme::$themes['demo'] = RAN_WP_Branch_Updater_EntrypointState::$next_version;
				if ( RAN_WP_Branch_Updater_EntrypointState::$activate_on_core ) {
					RAN_WP_Branch_Updater_EntrypointState::$stylesheet = 'demo';
				}
			}
			$complete = RAN_WP_Branch_Updater_EntrypointState::$actions['upgrader_process_complete'] ?? null;
			if ( is_callable( $complete ) ) {
				$complete( new stdClass(), $extra );
			}
			return true;
		}
	);
	$runner   = new BranchDeploymentRunner(
		$executor,
		$root . '/.maintenance',
		static fn ( BranchTarget $target ): string => $root . ( 'plugin' === $target->package_type ? '/plugins/' : '/themes/' ) . $target->slug
	);

	// 1. plugin() install (stays inactive) + update (preserves active state).
	RAN_WP_Branch_Updater_EntrypointState::reset();
	RAN_WP_Branch_Updater_EntrypointState::$next_version = '1.0.0';
	$lock = new RAN_WP_Branch_Updater_EntrypointLock();
	$res  = $runner->plugin(
		slug: 'demo',
		resolved_ref: 'ref-1',
		download: $copy_zip( $plugin_zip_v1 ),
		staging_directory: $root . '/custody',
		subdirectory: 'demo',
		expected_identifier: 'demo/demo.php',
		lock: $lock
	);
	$assert(
		array(
			'outcome'        => Outcome::DEPLOYED,
			'reason'         => null,
			'detail'         => null,
			'cleanup_failed' => false,
		) === $res
			&& 1 === $lock->calls
			&& 1 === RAN_WP_Branch_Updater_EntrypointState::$executes
			&& ! is_plugin_active( 'demo/demo.php' )
			&& 'ran_branch_updater' === RAN_WP_Branch_Updater_EntrypointState::$file_mod_ctx
			&& 0 < RAN_WP_Branch_Updater_EntrypointState::$plugin_cache_clears
			&& array() === glob( $root . '/custody/*' ),
		'plugin() install deploys inactive plugin, checks ran_branch_updater policy, clears plugin cache, and cleans custody'
	);

	// Fresh install unexpectedly activated settles as ACTIVATION_STATE_CHANGED.
	RAN_WP_Branch_Updater_EntrypointState::reset();
	RAN_WP_Branch_Updater_EntrypointState::$next_version     = '1.0.0';
	RAN_WP_Branch_Updater_EntrypointState::$activate_on_core = true;
	$res = $runner->plugin(
		slug: 'demo',
		resolved_ref: 'ref-1',
		download: $copy_zip( $plugin_zip_v1 ),
		staging_directory: $root . '/custody',
		subdirectory: 'demo',
		lock: new RAN_WP_Branch_Updater_EntrypointLock()
	);
	$assert( Outcome::ACTIVATION_STATE_CHANGED === $res['outcome'], 'plugin() install flags unexpected activation as ACTIVATION_STATE_CHANGED' );

	// plugin() update (inferred from non-null installed_identifier) preserves active state.
	RAN_WP_Branch_Updater_EntrypointState::reset();
	RAN_WP_Branch_Updater_EntrypointState::$installed_plugins['demo/demo.php'] = array( 'Version' => '1.0.0' );
	RAN_WP_Branch_Updater_EntrypointState::$active_plugins                     = array( 'demo/demo.php' );
	RAN_WP_Branch_Updater_EntrypointState::$next_version                       = '2.0.0';
	$lock = new RAN_WP_Branch_Updater_EntrypointLock();
	$res  = $runner->plugin(
		slug: 'demo',
		resolved_ref: 'ref-2',
		download: $copy_zip( $plugin_zip_v2 ),
		staging_directory: $root . '/custody',
		installed_identifier: 'demo/demo.php',
		subdirectory: 'demo',
		lock: $lock
	);
	$assert(
		Outcome::DEPLOYED === $res['outcome']
			&& null === $res['reason']
			&& null === $res['detail']
			&& ! $res['cleanup_failed']
			&& '2.0.0' === RAN_WP_Branch_Updater_EntrypointState::plugin_version( 'demo/demo.php' )
			&& is_plugin_active( 'demo/demo.php' )
			&& 1 === $lock->calls,
		'plugin() update deploys v2.0.0 and preserves active state'
	);

	// plugin() rollback with matching selected_commit + allow_downgrade=true deploys older version; invalid args throw InvalidArgumentException.
	$rollback_sha                                        = str_repeat( 'a', 40 );
	RAN_WP_Branch_Updater_EntrypointState::$next_version = '1.0.0';

	$res = $runner->plugin(
		slug: 'demo',
		resolved_ref: $rollback_sha,
		download: $copy_zip( $plugin_zip_v1 ),
		staging_directory: $root . '/custody',
		installed_identifier: 'demo/demo.php',
		subdirectory: 'demo',
		selected_commit: $rollback_sha,
		allow_downgrade: true,
		maximum_artifact_bytes: 1048576,
		lock: new RAN_WP_Branch_Updater_EntrypointLock()
	);
	$assert(
		Outcome::DEPLOYED === $res['outcome']
			&& '1.0.0' === RAN_WP_Branch_Updater_EntrypointState::plugin_version( 'demo/demo.php' ),
		'plugin() rollback with matching selected_commit and allow_downgrade=true deploys older version'
	);

	$invalid_thrown = false;
	try {
		$runner->plugin(
			slug: 'demo',
			resolved_ref: 'ref-1',
			download: $copy_zip( $plugin_zip_v1 ),
			staging_directory: $root . '/custody',
			installed_identifier: 'demo/demo.php',
			allow_downgrade: true
		);
	} catch ( InvalidArgumentException ) {
		$invalid_thrown = true;
	}
	$assert( $invalid_thrown, 'plugin() throws InvalidArgumentException when allow_downgrade is true without selected_commit' );

	// 2. theme() install (stays inactive) + update (active via get_template()).
	RAN_WP_Branch_Updater_EntrypointState::reset();
	RAN_WP_Branch_Updater_EntrypointState::$next_version = '1.0.0';
	$lock = new RAN_WP_Branch_Updater_EntrypointLock();
	$res  = $runner->theme(
		slug: 'demo',
		resolved_ref: 'ref-1',
		download: $copy_zip( $theme_zip_v1 ),
		staging_directory: $root . '/custody',
		subdirectory: 'demo',
		lock: $lock
	);
	$assert(
		array(
			'outcome'        => Outcome::DEPLOYED,
			'reason'         => null,
			'detail'         => null,
			'cleanup_failed' => false,
		) === $res
			&& 1 === $lock->calls
			&& 'default-theme' === get_stylesheet()
			&& 0 < RAN_WP_Branch_Updater_EntrypointState::$theme_cache_clears
			&& array() === glob( $root . '/custody/*' ),
		'theme() install deploys inactive theme, clears theme cache, and cleans custody'
	);

	RAN_WP_Branch_Updater_EntrypointState::reset();
	WP_Theme::$themes['demo']                            = '1.0.0';
	RAN_WP_Branch_Updater_EntrypointState::$template     = 'demo';
	RAN_WP_Branch_Updater_EntrypointState::$next_version = '2.0.0';
	$lock = new RAN_WP_Branch_Updater_EntrypointLock();
	$res  = $runner->theme(
		slug: 'demo',
		resolved_ref: 'ref-2',
		download: $copy_zip( $theme_zip_v2 ),
		staging_directory: $root . '/custody',
		installed_identifier: 'demo',
		subdirectory: 'demo',
		lock: $lock
	);
	$assert(
		Outcome::DEPLOYED === $res['outcome']
			&& null === $res['reason']
			&& ! $res['cleanup_failed']
			&& '2.0.0' === RAN_WP_Branch_Updater_EntrypointState::theme_version( 'demo' )
			&& 1 === $lock->calls,
		'theme() update deploys v2.0.0 and preserves parent-template active state'
	);

	// 3. Multisite refusal (Outcome::POLICY_BLOCKED) before download or lock for both plugin() and theme().
	foreach ( array( 'plugin', 'theme' ) as $method ) {
		RAN_WP_Branch_Updater_EntrypointState::reset();
		RAN_WP_Branch_Updater_EntrypointState::$multisite = true;
		$downloaded                                       = false;
		$lock = new RAN_WP_Branch_Updater_EntrypointLock();
		$res  = $runner->{$method}(
			slug: 'demo',
			resolved_ref: 'ref-1',
			download: static function () use ( &$downloaded ): void {
				$downloaded = true;
			},
			staging_directory: $root . '/custody',
			lock: $lock
		);
		$assert(
			Outcome::POLICY_BLOCKED === $res['outcome']
				&& null === $res['reason']
				&& ! $downloaded
				&& 0 === $lock->calls,
			$method . '() refuses multisite with Outcome::POLICY_BLOCKED before download or lock'
		);
	}

	// 4. File-mod policy refusal for both plugin and theme entrypoints.
	foreach ( array( 'plugin', 'theme' ) as $method ) {
		RAN_WP_Branch_Updater_EntrypointState::reset();
		RAN_WP_Branch_Updater_EntrypointState::$file_mods_allowed = false;
		$downloaded = false;
		$lock       = new RAN_WP_Branch_Updater_EntrypointLock();
		$res        = $runner->{$method}(
			slug: 'demo',
			resolved_ref: 'ref-1',
			download: static function () use ( &$downloaded ): void {
				$downloaded = true;
			},
			staging_directory: $root . '/custody',
			lock: $lock
		);
		$assert(
			Outcome::POLICY_BLOCKED === $res['outcome']
				&& null === $res['reason']
				&& 'ran_branch_updater' === RAN_WP_Branch_Updater_EntrypointState::$file_mod_ctx
				&& ! $downloaded
				&& 0 === $lock->calls,
			$method . '() refuses when wp_is_file_mod_allowed(ran_branch_updater) is false'
		);
	}

	// 5. Empty and corrupt downloads return ARCHIVE_DOWNLOAD_FAILED + ZIP_INVALID in result array.
	foreach ( array( 'plugin', 'theme' ) as $method ) {
		foreach ( array(
			'empty' => '',
			'bad'   => 'not a zip',
		) as $label => $bytes ) {
			RAN_WP_Branch_Updater_EntrypointState::reset();
			$lock = new RAN_WP_Branch_Updater_EntrypointLock();
			$res  = $runner->{$method}(
				slug: 'demo',
				resolved_ref: 'ref-1',
				download: static function ( string $destination, int $maximum_bytes ) use ( $bytes ): void {
					unset( $maximum_bytes );
					if ( '' !== $bytes ) {
						// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write corrupt bytes into test custody destination.
						file_put_contents( $destination, $bytes );
					}
				},
				staging_directory: $root . '/custody',
				lock: $lock
			);
			$assert(
				Outcome::ARCHIVE_DOWNLOAD_FAILED === $res['outcome']
					&& FailureReason::ZIP_INVALID === $res['reason']
					&& null === $res['detail']
					&& ! $res['cleanup_failed']
					&& 0 === $lock->calls
					&& array() === glob( $root . '/custody/*' ),
				$method . '() ' . $label . ' download returns ARCHIVE_DOWNLOAD_FAILED + ZIP_INVALID'
			);
		}
	}

	// 6. BranchFailure::host_outcome('provider_rate_limited') inside $download propagates cleanly in result array.
	foreach ( array( 'plugin', 'theme' ) as $method ) {
		RAN_WP_Branch_Updater_EntrypointState::reset();
		$lock = new RAN_WP_Branch_Updater_EntrypointLock();
		$res  = $runner->{$method}(
			slug: 'demo',
			resolved_ref: 'ref-1',
			download: static function (): never {
				throw BranchFailure::host_outcome( 'provider_rate_limited', null, 'http_429' );
			},
			staging_directory: $root . '/custody',
			lock: $lock
		);
		$assert(
			'provider_rate_limited' === $res['outcome']
				&& null === $res['reason']
				&& 'http_429' === $res['detail']
				&& ! $res['cleanup_failed']
				&& 0 === $lock->calls
				&& array() === glob( $root . '/custody/*' ),
			$method . '() propagates host_outcome string cleanly without TypeError'
		);
	}

	// 7. Ambiguous BranchFailure escapes by throwing (both from lock and from $download).
	foreach ( array( 'plugin', 'theme' ) as $method ) {
		RAN_WP_Branch_Updater_EntrypointState::reset();
		$lock   = new RAN_WP_Branch_Updater_EntrypointLock( BranchFailure::ambiguous( FailureReason::LOCK_STORAGE, 'db unavailable' ) );
		$caught = null;
		try {
			$runner->{$method}(
				slug: 'demo',
				resolved_ref: 'ref-1',
				download: $copy_zip( 'plugin' === $method ? $plugin_zip_v1 : $theme_zip_v1 ),
				staging_directory: $root . '/custody',
				subdirectory: 'demo',
				lock: $lock
			);
		} catch ( BranchFailure $failure ) {
			$caught = $failure;
		}
		$assert(
			$caught instanceof BranchFailure
				&& $caught->ambiguous
				&& FailureReason::LOCK_STORAGE === $caught->reason
				&& array() === glob( $root . '/custody/*' ),
			$method . '() rethrows ambiguous lock BranchFailure and cleans up archive'
		);

		RAN_WP_Branch_Updater_EntrypointState::reset();
		$caught = null;
		try {
			$runner->{$method}(
				slug: 'demo',
				resolved_ref: 'ref-1',
				download: static function (): never {
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Test fixture throws typed ambiguous BranchFailure.
					throw BranchFailure::ambiguous( FailureReason::DURABILITY_UNCERTAIN, 'uncertain state' );
				},
				staging_directory: $root . '/custody',
				lock: new RAN_WP_Branch_Updater_EntrypointLock()
			);
		} catch ( BranchFailure $failure ) {
			$caught = $failure;
		}
		$assert(
			$caught instanceof BranchFailure
				&& $caught->ambiguous
				&& FailureReason::DURABILITY_UNCERTAIN === $caught->reason,
			$method . '() rethrows ambiguous BranchFailure thrown inside $download'
		);
	}

	// 8. Ambiguous > 1 plugin files in target folder fails closed on install (never guesses, even with expected_identifier).
	RAN_WP_Branch_Updater_EntrypointState::reset();
	RAN_WP_Branch_Updater_EntrypointState::$installed_plugins = array(
		'demo/first.php'        => array( 'Version' => '1.0.0' ),
		'demo/second.php'       => array( 'Version' => '1.0.0' ),
		'demo/nested/extra.php' => array( 'Version' => '1.0.0' ),
		'other/other.php'       => array( 'Version' => '1.0.0' ),
	);

	$downloaded = false;
	$lock       = new RAN_WP_Branch_Updater_EntrypointLock();
	$res        = $runner->plugin(
		slug: 'demo',
		resolved_ref: 'ref-1',
		download: static function () use ( &$downloaded ): void {
			$downloaded = true;
		},
		staging_directory: $root . '/custody',
		subdirectory: 'demo',
		expected_identifier: 'demo/first.php',
		lock: $lock
	);
	$assert(
		Outcome::POLICY_BLOCKED === $res['outcome']
			&& FailureReason::MULTIPLE_PLUGINS === $res['reason']
			&& ! $downloaded
			&& 0 === $lock->calls,
		'plugin() install fails closed with POLICY_BLOCKED + MULTIPLE_PLUGINS when > 1 top-level plugin files exist in target folder'
	);

	// Nested or sibling plugin entries do not trigger MULTIPLE_PLUGINS on single-level scan.
	RAN_WP_Branch_Updater_EntrypointState::reset();
	RAN_WP_Branch_Updater_EntrypointState::$installed_plugins = array(
		'demo/nested/extra.php' => array( 'Version' => '1.0.0' ),
		'other/demo.php'        => array( 'Version' => '1.0.0' ),
		'demo.php'              => array( 'Version' => '1.0.0' ),
	);
	RAN_WP_Branch_Updater_EntrypointState::$next_version      = '1.0.0';
	$res = $runner->plugin(
		slug: 'demo',
		resolved_ref: 'ref-1',
		download: $copy_zip( $plugin_zip_v1 ),
		staging_directory: $root . '/custody',
		subdirectory: 'demo',
		lock: new RAN_WP_Branch_Updater_EntrypointLock()
	);
	$assert( Outcome::DEPLOYED === $res['outcome'], 'plugin() install ignores nested, sibling, and root-level plugin files' );

	// 9. DISALLOW_FILE_MODS refusal (Outcome::POLICY_BLOCKED) even when wp_is_file_mod_allowed() returns true.
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- WordPress defines DISALLOW_FILE_MODS.
	define( 'DISALLOW_FILE_MODS', true );
	foreach ( array( 'plugin', 'theme' ) as $method ) {
		RAN_WP_Branch_Updater_EntrypointState::reset();
		$downloaded = false;
		$lock       = new RAN_WP_Branch_Updater_EntrypointLock();
		$res        = $runner->{$method}(
			slug: 'demo',
			resolved_ref: 'ref-1',
			download: static function () use ( &$downloaded ): void {
				$downloaded = true;
			},
			staging_directory: $root . '/custody',
			lock: $lock
		);
		$assert(
			Outcome::POLICY_BLOCKED === $res['outcome']
				&& null === $res['reason']
				&& ! $downloaded
				&& 0 === $lock->calls,
			$method . '() refuses when DISALLOW_FILE_MODS is true even if wp_is_file_mod_allowed() returns true'
		);
	}
} finally {
	if ( is_dir( $root ) ) {
		foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST ) as $entry ) {
			if ( $entry->isDir() ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove isolated fixture directories.
				rmdir( $entry->getPathname() );
			} else {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove isolated fixture files.
				unlink( $entry->getPathname() );
			}
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove isolated fixture root.
		rmdir( $root );
	}
}

echo "PASS 1.0 runner plugin() and theme() entrypoints, WordPress policy/target defaults, host_outcome, and ambiguity proofs\n";
