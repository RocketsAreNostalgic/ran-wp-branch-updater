<?php
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Standalone process-local variables never enter WordPress runtime; declarations remain checked.
declare(strict_types=1);

require dirname( __DIR__ ) . '/vendor/autoload.php';
require_once __DIR__ . '/Support/WordPressErrorStub.php';

use RAN\WPBranchUpdater\V1\Archive\PreparedArchive;
use RAN\WPBranchUpdater\V1\Contract\BranchHost;
use RAN\WPBranchUpdater\V1\Contract\PreparedPackageArtifact;
use RAN\WPBranchUpdater\V1\GitHubFixtureProvider;
use RAN\WPBranchUpdater\V1\Runtime\BranchDeploymentRunner;
use RAN\WPBranchUpdater\V1\Runtime\BranchFailure;
use RAN\WPBranchUpdater\V1\Runtime\BranchTarget;
use RAN\WPBranchUpdater\V1\Runtime\FailureReason;
use RAN\WPBranchUpdater\V1\Runtime\Outcome;
use RAN\WPBranchUpdater\V1\WordPress\CorePackageExecutionResult;
use RAN\WPBranchUpdater\V1\WordPress\WordPressCorePackageExecutor;
use RAN\WPBranchUpdater\V1\WordPress\WordPressUpdaterLock;

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Test-only WordPress hook state holder.
final class RAN_WP_Branch_Updater_WordPressState {
	public static int $hook_calls            = 0;
	public static int|false $priority        = false;
	public static bool $maintenance          = false;
	public static bool $multisite            = false;
	public static string $fs_method          = 'direct';
	public static ?object $fs_mutated_global = null;
	public static bool $use_ziparchive       = true;
	/** @var array<string,callable> */
	public static array $filters = array();
	/** @var array<string,array<int,list<callable>>> */
	public static array $filters_by_priority = array();
	/** @var list<array{string,mixed,int}> */
	public static array $removed_filters = array();
	/** @var array<string,array<int,list<callable>>> */
	public static array $actions = array();
	/** @var array<string,array<int,array<string,int>>> */
	public static array $action_args = array();
	/** @var list<string> */
	public static array $current_filters = array();
	public static function in_maintenance(): bool {
		return self::$maintenance;
	}
	/** @return list<string> */
	public static function active_filters(): array {
		return self::$current_filters;
	}
	public static function apply_registered_filters( string $hook_name, mixed $value, mixed ...$args ): mixed {
		$priorities = array_keys( self::$filters_by_priority[ $hook_name ] ?? array() );
		sort( $priorities );
		foreach ( $priorities as $priority ) {
			foreach ( self::$filters_by_priority[ $hook_name ][ $priority ] ?? array() as $callback ) {
				$value = $callback( $value, ...$args );
			}
		}
		return $value;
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

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Standalone unit-test stand-in aliased to WP_Upgrader at runtime for temp-backup shutdown recovery.
class RAN_WP_Branch_Updater_FatalUpgrader {
	public mixed $result = null;
	/** @var list<array{slug:string,src:string,dir:string}> */
	protected array $temp_backups = array();
	/** @var list<array{slug:string,src:string,dir:string}> */
	protected array $temp_restores   = array();
	public bool $restore_should_fail = false;
	public bool $restore_should_exit = false;
	public bool $delete_should_exit  = false;
	public int $restore_calls        = 0;
	public int $delete_calls         = 0;
	public int $maintenance_clears   = 0;
	public int $maintenance_enables  = 0;
	/** @var list<string> */
	public array $events = array();

	/** @param list<array{slug:string,src:string,dir:string}> $backups */
	public function seed_temp_backups( array $backups ): void {
		$this->temp_backups = $backups;
	}

	/** @param list<array{slug:string,src:string,dir:string}> $restores */
	public function seed_temp_restores( array $restores ): void {
		$this->temp_restores = $restores;
	}

	/** @param array<int,array<string,string>> $temp_backups */
	public function restore_temp_backup( array $temp_backups = array() ): bool|WP_Error {
		++$this->restore_calls;
		$this->events[] = 'restore';
		if ( $this->restore_should_exit ) {
			exit( 1 );
		}
		$targets = array() === $temp_backups ? $this->temp_restores : $temp_backups;
		if ( array() === $targets ) {
			return false;
		}
		if ( $this->restore_should_fail ) {
			return new WP_Error( 'temp_backup_restore_failed', 'simulated failure' );
		}
		return true;
	}

	/** @param array<int,array<string,string>> $temp_backups */
	public function delete_temp_backup( array $temp_backups = array() ): bool|WP_Error {
		unset( $temp_backups );
		++$this->delete_calls;
		$this->events[] = 'delete';
		if ( $this->delete_should_exit ) {
			exit( 1 );
		}
		return true;
	}

	public function maintenance_mode( bool $enable = false ): void {
		if ( ! defined( 'ABSPATH' ) ) {
			return;
		}
		if ( $enable ) {
			++$this->maintenance_enables;
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Re-create synthetic fixture maintenance marker.
			file_put_contents( ABSPATH . '.maintenance', '<?php $upgrading = ' . time() . ';' );
			return;
		}
		if ( is_file( ABSPATH . '.maintenance' ) ) {
			++$this->maintenance_clears;
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Clear synthetic fixture maintenance marker.
			unlink( ABSPATH . '.maintenance' );
		}
	}
}
if ( ! class_exists( 'WP_Upgrader', false ) ) {
	class_alias( RAN_WP_Branch_Updater_FatalUpgrader::class, 'WP_Upgrader' );
}
// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Standalone direct-filesystem test double aliased to WP_Filesystem_Direct at runtime.
class RAN_WP_Branch_Updater_DirectFilesystem {
	public string $method = 'direct';
	public function move( string $source, string $destination, bool $overwrite = false ): bool {
		if ( ! $overwrite && file_exists( $destination ) ) {
			return false;
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Local temp fixture directory rename.
		return rename( $source, $destination );
	}
}
if ( ! class_exists( 'WP_Filesystem_Direct', false ) ) {
	class_alias( RAN_WP_Branch_Updater_DirectFilesystem::class, 'WP_Filesystem_Direct' );
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Test-only database double.
final class RAN_WP_Branch_Updater_WordPressDatabase {
	public string $options             = 'wp_options';
	public string $last_error          = '';
	public ?Throwable $query_failure   = null;
	public ?Throwable $get_row_failure = null;
	public ?Throwable $prepare_failure = null;
	/** @var list<int|false> */
	public array $inserts = array();
	/** @var list<int|false> */
	public array $deletes = array();
	/** @var list<string|null> */
	public array $stored = array();
	/** @var list<string|null> */
	public array $core_stored = array();
	/** @var list<string> */
	public array $queries = array();
	public function current_last_error(): string {
		return $this->last_error;
	}
	public function delete_query_count(): int {
		return count( array_filter( $this->queries, static fn ( string $sql ): bool => str_starts_with( $sql, 'DELETE ' ) ) );
	}
	public function prepare( string $query, mixed ...$arguments ): string {
		if ( null !== $this->prepare_failure ) {
			$failure               = $this->prepare_failure;
			$this->prepare_failure = null;
			throw $failure;
		}
		return $query . ' ' . implode( ' ', array_map( 'strval', $arguments ) );
	}
	public function query( string $sql ): int|false {
		$this->queries[] = $sql;
		if ( null !== $this->query_failure ) {
			$failure             = $this->query_failure;
			$this->query_failure = null;
			throw $failure;
		}
		return ( str_starts_with( $sql, 'INSERT' ) ? array_shift( $this->inserts ) : array_shift( $this->deletes ) ) ?? false;
	}
	public function get_row( string $sql ): ?object {
		$this->queries[] = $sql;
		if ( null !== $this->get_row_failure ) {
			$failure               = $this->get_row_failure;
			$this->get_row_failure = null;
			throw $failure;
		}
		$value = str_contains( $sql, 'core_updater.lock' ) ? array_shift( $this->core_stored ) : array_shift( $this->stored );
		return null === $value ? null : (object) array( 'option_value' => $value );
	}
}

// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress multisite stub.
function is_multisite(): bool {
	return RAN_WP_Branch_Updater_WordPressState::$multisite;
}
// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound, Generic.CodeAnalysis.UnusedFunctionParameter.Found, Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- WordPress function stubs.
function add_filter( string $hook_name, callable $callback, int $priority = 10, int $accepted_args = 1 ): bool {
	++RAN_WP_Branch_Updater_WordPressState::$hook_calls;
	RAN_WP_Branch_Updater_WordPressState::$filters[ $hook_name ]                            = $callback;
	RAN_WP_Branch_Updater_WordPressState::$filters_by_priority[ $hook_name ][ $priority ][] = $callback;
	return true;
}
// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound, Generic.CodeAnalysis.UnusedFunctionParameter.Found, Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- WordPress function stubs.
function remove_filter( string $hook_name, callable $callback, int $priority = 10 ): bool {
	++RAN_WP_Branch_Updater_WordPressState::$hook_calls;
	RAN_WP_Branch_Updater_WordPressState::$removed_filters[] = array( $hook_name, $callback, $priority );
	unset( RAN_WP_Branch_Updater_WordPressState::$filters[ $hook_name ] );
	if ( isset( RAN_WP_Branch_Updater_WordPressState::$filters_by_priority[ $hook_name ][ $priority ] ) ) {
		RAN_WP_Branch_Updater_WordPressState::$filters_by_priority[ $hook_name ][ $priority ] = array_values(
			array_filter(
				RAN_WP_Branch_Updater_WordPressState::$filters_by_priority[ $hook_name ][ $priority ],
				static fn ( callable $entry ): bool => $entry !== $callback
			)
		);
		if ( array() === RAN_WP_Branch_Updater_WordPressState::$filters_by_priority[ $hook_name ][ $priority ] ) {
			unset( RAN_WP_Branch_Updater_WordPressState::$filters_by_priority[ $hook_name ][ $priority ] );
		}
	}
	return true;
}
// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound, Generic.CodeAnalysis.UnusedFunctionParameter.Found, Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- WordPress function stubs.
function add_action( string $hook_name, callable $callback, int $priority = 10, int $accepted_args = 1 ): bool {
	++RAN_WP_Branch_Updater_WordPressState::$hook_calls;
	RAN_WP_Branch_Updater_WordPressState::$actions[ $hook_name ][ $priority ][] = $callback;
	if ( is_string( $callback ) ) {
		RAN_WP_Branch_Updater_WordPressState::$action_args[ $hook_name ][ $priority ][ $callback ] = $accepted_args;
	}
	return true;
}
// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound, Generic.CodeAnalysis.UnusedFunctionParameter.Found, Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- WordPress function stubs.
function remove_action( string $hook_name, callable $callback, int $priority = 10 ): bool {
	++RAN_WP_Branch_Updater_WordPressState::$hook_calls;
	if ( isset( RAN_WP_Branch_Updater_WordPressState::$actions[ $hook_name ][ $priority ] ) ) {
		RAN_WP_Branch_Updater_WordPressState::$actions[ $hook_name ][ $priority ] = array_values(
			array_filter(
				RAN_WP_Branch_Updater_WordPressState::$actions[ $hook_name ][ $priority ],
				static fn ( callable $entry ): bool => $entry !== $callback
			)
		);
	}
	if ( is_string( $callback ) ) {
		unset( RAN_WP_Branch_Updater_WordPressState::$action_args[ $hook_name ][ $priority ][ $callback ] );
	}
	return true;
}
// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound, Generic.CodeAnalysis.UnusedFunctionParameter.Found, Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- WordPress filter stub for unzip_file_use_ziparchive.
function apply_filters( string $hook_name, mixed $value, mixed ...$args ): mixed {
	if ( 'unzip_file_use_ziparchive' === $hook_name ) {
		return RAN_WP_Branch_Updater_WordPressState::$use_ziparchive;
	}
	return $value;
}
/** @param callable|string|array<int,mixed>|false $callback */
// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound, Generic.CodeAnalysis.UnusedFunctionParameter.Found, Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- WordPress function stubs.
function has_action( string $hook_name, callable|string|array|false $callback = false ): int|false {
	++RAN_WP_Branch_Updater_WordPressState::$hook_calls;
	if ( false !== $callback ) {
		foreach ( RAN_WP_Branch_Updater_WordPressState::$actions[ $hook_name ] ?? array() as $prio => $entries ) {
			foreach ( $entries as $entry ) {
				if ( $entry === $callback ) {
					return $prio;
				}
			}
		}
	}
	return RAN_WP_Branch_Updater_WordPressState::$priority;
}
// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function stub.
function trailingslashit( string $value ): string {
	return rtrim( $value, '/' ) . '/';
}
// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress filesystem method stub.
function get_filesystem_method(): string {
	if ( null !== RAN_WP_Branch_Updater_WordPressState::$fs_mutated_global ) {
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Model a filesystem_method filter replacing $wp_filesystem during get_filesystem_method().
		$GLOBALS['wp_filesystem'] = RAN_WP_Branch_Updater_WordPressState::$fs_mutated_global;
	}
	return RAN_WP_Branch_Updater_WordPressState::$fs_method;
}

$assert = static function ( bool $actual, string $message ): void {
	if ( ! $actual ) {
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- CLI assertion diagnostics are not HTML; preserve the actual failing fixture detail.
		throw new RuntimeException( 'FAIL: ' . $message );
	}
};

$root = rtrim( sys_get_temp_dir(), '/\\' ) . '/branch-reasons-wordpress-' . bin2hex( random_bytes( 8 ) );
foreach ( array( '/wp/wp-admin/includes', '/custody' ) as $directory ) {
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Isolated temporary directory.
	if ( ! mkdir( $root . $directory, 0700, true ) ) {
		throw new RuntimeException( 'Cannot create WordPress failure reason fixture directory.' );
	}
}
foreach ( array( 'file', 'plugin', 'theme' ) as $include ) {
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Empty include stubs.
	file_put_contents( $root . '/wp/wp-admin/includes/' . $include . '.php', "<?php\n" );
}
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- WordPress defines ABSPATH.
define( 'ABSPATH', $root . '/wp/' );
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- WordPress defines WP_PLUGIN_DIR.
define( 'WP_PLUGIN_DIR', $root . '/wp/wp-content/plugins' );

$sequence   = 0;
$make_zip   = static function ( array $entries ) use ( $root, &$sequence ): string {
	$archive_path = sprintf( '%s/fixture-%03d.zip', $root, ++$sequence );
	$zip          = new ZipArchive();
	$zip->open( $archive_path, ZipArchive::CREATE | ZipArchive::OVERWRITE );
	foreach ( $entries as $name => $contents ) {
		$zip->addFromString( $name, $contents );
	}
	$zip->close();
	return $archive_path;
};
$prepared   = static function ( string $type, array $entries, string $operation = 'install' ) use ( $root, $make_zip ): array {
	$archive_path = $make_zip( $entries );
	$target       = new BranchTarget( $type, 'demo', $operation, 'demo', 'update' === $operation ? ( 'plugin' === $type ? 'demo/demo.php' : 'demo' ) : null );
	$provider     = new GitHubFixtureProvider( $archive_path, 'abc123' );
	$artifact     = PreparedArchive::download_and_validate( $provider->resolved_ref(), $provider->acquire(), $target, $root . '/custody' );
	return array( $target, $artifact );
};
$plugin_zip = array( 'repository/demo/demo.php' => "<?php\n/*\nPlugin Name: Demo\nVersion: 1.2.3\n*/\n" );
$theme_zip  = static fn( string $extra = '' ): array => array( 'repository/demo/style.css' => "/*\nTheme Name: Demo\nVersion: 1.2.3\n" . $extra . "*/\n" );

$admit_source = static function ( object $upgrader, array $extra ) use ( $root, $assert ): mixed {
	$remote = $root . '/admit-' . bin2hex( random_bytes( 4 ) );
	$src    = $remote . '/repo';
	$sub    = $src . '/demo';
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create temp source admission directory for real priority-10 + PHP_INT_MAX filter chain.
	$assert( mkdir( $sub, 0700, true ), 'create temp source admission directory' );
	$prev_fs = $GLOBALS['wp_filesystem'] ?? null;
	// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Temporary direct-filesystem stub for source_selection_filter() proof.
	$GLOBALS['wp_filesystem'] = new RAN_WP_Branch_Updater_DirectFilesystem();
	try {
		return RAN_WP_Branch_Updater_WordPressState::apply_registered_filters( 'upgrader_source_selection', $src, $remote, $upgrader, $extra );
	} finally {
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore standalone fixture $wp_filesystem global.
		$GLOBALS['wp_filesystem'] = $prev_fs;
	}
};

$cli_args = is_array( $argv ?? null ) ? $argv : array();
if ( isset( $cli_args[1] ) && is_string( $cli_args[1] ) && str_starts_with( $cli_args[1], '--ob-probe=' ) ) {
	$ob_spec     = explode( ':', substr( $cli_args[1], strlen( '--ob-probe=' ) ) );
	$ob_type     = $ob_spec[0];
	$ob_action   = $ob_spec[1] ?? 'update';
	$ob_mode     = $ob_spec[2] ?? 'ok';
	$report_path = is_string( $cli_args[2] ?? null ) ? $cli_args[2] : '';
	// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Pass source-admission helper and mode into the isolated child WP_Upgrader stub.
	$GLOBALS['ran_wp_branch_updater_ob_admit'] = $admit_source;
	// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Pass child probe mode into the isolated WP_Upgrader stub.
	$GLOBALS['ran_wp_branch_updater_ob_mode'] = $ob_mode;
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write isolated child-only WP_Upgrader stub to exercise real run_core_operation() hooks, skin properties, and output-buffer cleanup.
	file_put_contents(
		ABSPATH . 'wp-admin/includes/class-wp-upgrader.php',
		"<?php\n"
		. "function wp_clean_themes_cache(): void {}\n"
		. "if ( ! class_exists( 'WP_Hook', false ) ) {\n"
		. "\tclass WP_Hook { public array \$callbacks = array(); }\n"
		. "}\n"
		. "class Automatic_Upgrader_Skin {}\n"
		. "class Plugin_Upgrader extends WP_Upgrader {\n"
		. "\tpublic mixed \$skin = null;\n"
		. "\tpublic function __construct( mixed \$skin = null ) { \$this->skin = \$skin; }\n"
		. "\tpublic function delete_old_plugin(): void {}\n"
		. "\tpublic function check_package( mixed \$source = null ): mixed { return \$source; }\n"
		. "\tpublic function install( string \$package, array \$args = array() ): bool {\n"
		. "\t\tunset( \$package, \$args );\n"
		. "\t\tadd_filter( 'upgrader_source_selection', array( \$this, 'check_package' ), 10 );\n"
		. "\t\tob_start( null, 0, PHP_OUTPUT_HANDLER_FLUSHABLE );\n"
		. "\t\tob_start();\n"
		. "\t\t\$GLOBALS['ran_wp_branch_updater_ob_peak'] = ob_get_level();\n"
		. "\t\t( \$GLOBALS['ran_wp_branch_updater_ob_admit'] )( \$this, array( 'type' => 'plugin', 'action' => 'install' ) );\n"
		. "\t\t\$async = RAN_WP_Branch_Updater_WordPressState::apply_registered_filters( 'async_update_translation', true );\n"
		. "\t\tforeach ( RAN_WP_Branch_Updater_WordPressState::\$actions['upgrader_process_complete'][100] ?? array() as \$cb ) {\n"
		. "\t\t\t\$cb( \$this, array( 'type' => 'plugin', 'action' => 'install' ) );\n"
		. "\t\t\tif ( false !== \$async ) {\n"
		. "\t\t\t\t\$cb( \$this, array( 'type' => 'translation', 'action' => 'update' ) );\n"
		. "\t\t\t}\n"
		. "\t\t}\n"
		. "\t\treturn true;\n"
		. "\t}\n"
		. "\tpublic function bulk_upgrade( array \$plugins, array \$args = array() ): array {\n"
		. "\t\tunset( \$args );\n"
		. "\t\tadd_filter( 'upgrader_clear_destination', array( \$this, 'delete_old_plugin' ), 10 );\n"
		. "\t\tadd_filter( 'upgrader_source_selection', array( \$this, 'check_package' ), 10 );\n"
		. "\t\tif ( is_object( \$this->skin ) ) {\n"
		. "\t\t\t\$this->skin->plugin_info = array( 'Name' => 'Demo' );\n"
		. "\t\t\t\$this->skin->plugin_active = true;\n"
		. "\t\t\t\$this->skin->plugin_network_active = true;\n"
		. "\t\t}\n"
		. "\t\tob_start( null, 0, PHP_OUTPUT_HANDLER_FLUSHABLE );\n"
		. "\t\tob_start();\n"
		. "\t\t\$GLOBALS['ran_wp_branch_updater_ob_peak'] = ob_get_level();\n"
		. "\t\tif ( 'noop' === ( \$GLOBALS['ran_wp_branch_updater_ob_mode'] ?? 'ok' ) ) {\n"
		. "\t\t\tforeach ( RAN_WP_Branch_Updater_WordPressState::\$actions['upgrader_process_complete'][100] ?? array() as \$cb ) {\n"
		. "\t\t\t\t\$cb( \$this, array( 'type' => 'plugin', 'action' => 'update', 'bulk' => true, 'plugins' => \$plugins ) );\n"
		. "\t\t\t}\n"
		. "\t\t\treturn array( \$plugins[0] => true );\n"
		. "\t\t}\n"
		. "\t\t\$src = ( \$GLOBALS['ran_wp_branch_updater_ob_admit'] )( \$this, array( 'plugin' => \$plugins[0] ) );\n"
		. "\t\tforeach ( RAN_WP_Branch_Updater_WordPressState::\$actions['upgrader_process_complete'][100] ?? array() as \$cb ) {\n"
		. "\t\t\tif ( 'foreign_complete' === ( \$GLOBALS['ran_wp_branch_updater_ob_mode'] ?? 'ok' ) ) {\n"
		. "\t\t\t\t\$cb( new WP_Upgrader(), array( 'type' => 'translation', 'action' => 'update' ) );\n"
		. "\t\t\t\t\$cb( new WP_Upgrader(), array( 'type' => 'plugin', 'action' => 'update', 'bulk' => true, 'plugins' => array( 'other/other.php' ) ) );\n"
		. "\t\t\t} elseif ( 'foreign_match' === ( \$GLOBALS['ran_wp_branch_updater_ob_mode'] ?? 'ok' ) ) {\n"
		. "\t\t\t\t\$cb( new WP_Upgrader(), array( 'type' => 'plugin', 'action' => 'update', 'bulk' => true, 'plugins' => \$plugins ) );\n"
		. "\t\t\t} elseif ( 'self_mismatch' === ( \$GLOBALS['ran_wp_branch_updater_ob_mode'] ?? 'ok' ) ) {\n"
		. "\t\t\t\t\$cb( \$this, array( 'type' => 'translation', 'action' => 'update' ) );\n"
		. "\t\t\t}\n"
		. "\t\t\t\$cb( \$this, array( 'type' => 'plugin', 'action' => 'update', 'bulk' => true, 'plugins' => \$plugins ) );\n"
		. "\t\t}\n"
		. "\t\treturn array(\n"
		. "\t\t\t\$plugins[0] => array(\n"
		. "\t\t\t\t'source'             => is_string( \$src ) ? \$src : '/tmp/demo/',\n"
		. "\t\t\t\t'source_files'       => array( 'demo.php' ),\n"
		. "\t\t\t\t'destination'        => '/tmp/plugins/demo/',\n"
		. "\t\t\t\t'destination_name'   => 'demo',\n"
		. "\t\t\t\t'local_destination'  => '/tmp/plugins',\n"
		. "\t\t\t\t'remote_destination' => '/tmp/plugins/demo/',\n"
		. "\t\t\t\t'clear_destination'  => true,\n"
		. "\t\t\t),\n"
		. "\t\t);\n"
		. "\t}\n"
		. "}\n"
		. "class Theme_Upgrader extends WP_Upgrader {\n"
		. "\tpublic mixed \$skin = null;\n"
		. "\tpublic function __construct( mixed \$skin = null ) { \$this->skin = \$skin; }\n"
		. "\tpublic function current_before(): void {}\n"
		. "\tpublic function current_after(): void {}\n"
		. "\tpublic function delete_old_theme(): void {}\n"
		. "\tpublic function check_package( mixed \$source = null ): mixed { return \$source; }\n"
		. "\tpublic function check_parent_theme_filter(): void {}\n"
		. "\tpublic function install( string \$package, array \$args = array() ): bool {\n"
		. "\t\tunset( \$package, \$args );\n"
		. "\t\tadd_filter( 'upgrader_source_selection', array( \$this, 'check_package' ), 10 );\n"
		. "\t\tadd_filter( 'upgrader_post_install', array( \$this, 'check_parent_theme_filter' ), 10 );\n"
		. "\t\tremove_action( 'upgrader_process_complete', 'wp_clean_themes_cache', 9 );\n"
		. "\t\tob_start( null, 0, PHP_OUTPUT_HANDLER_FLUSHABLE );\n"
		. "\t\tob_start();\n"
		. "\t\t\$GLOBALS['ran_wp_branch_updater_ob_peak'] = ob_get_level();\n"
		. "\t\t( \$GLOBALS['ran_wp_branch_updater_ob_admit'] )( \$this, array( 'type' => 'theme', 'action' => 'install' ) );\n"
		. "\t\t\$async = RAN_WP_Branch_Updater_WordPressState::apply_registered_filters( 'async_update_translation', true );\n"
		. "\t\tforeach ( RAN_WP_Branch_Updater_WordPressState::\$actions['upgrader_process_complete'][100] ?? array() as \$cb ) {\n"
		. "\t\t\t\$cb( \$this, array( 'type' => 'theme', 'action' => 'install' ) );\n"
		. "\t\t\tif ( false !== \$async ) {\n"
		. "\t\t\t\t\$cb( \$this, array( 'type' => 'translation', 'action' => 'update' ) );\n"
		. "\t\t\t}\n"
		. "\t\t}\n"
		. "\t\treturn true;\n"
		. "\t}\n"
		. "\tpublic function upgrade( string \$theme, array \$args = array() ): bool {\n"
		. "\t\tunset( \$args );\n"
		. "\t\tadd_action( 'upgrader_process_complete', 'wp_clean_themes_cache', 9, 0 );\n"
		. "\t\tob_start( null, 0, PHP_OUTPUT_HANDLER_FLUSHABLE );\n"
		. "\t\tob_start();\n"
		. "\t\t\$GLOBALS['ran_wp_branch_updater_ob_peak'] = ob_get_level();\n"
		. "\t\tif ( 'noop' !== ( \$GLOBALS['ran_wp_branch_updater_ob_mode'] ?? 'ok' ) ) {\n"
		. "\t\t\t( \$GLOBALS['ran_wp_branch_updater_ob_admit'] )( \$this, array( 'type' => 'theme', 'action' => 'update', 'theme' => \$theme ) );\n"
		. "\t\t}\n"
		. "\t\tforeach ( RAN_WP_Branch_Updater_WordPressState::\$actions['upgrader_process_complete'][100] ?? array() as \$cb ) {\n"
		. "\t\t\t\$cb( \$this, array( 'type' => 'theme', 'action' => 'update', 'theme' => \$theme ) );\n"
		. "\t\t}\n"
		. "\t\treturn true;\n"
		. "\t}\n"
		. "}\n"
	);
	require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
	if ( 'theme' === $ob_type && 'install' === $ob_action ) {
		$pre_hook               = new \WP_Hook();
		$pre_hook->callbacks[9] = array(
			'wp_clean_themes_cache' => array(
				'function'      => static function (): void {},
				'accepted_args' => 2,
			),
		);
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Model pre-existing priority-9 wp_clean_themes_cache registration before theme install.
		$GLOBALS['wp_filter'] = array( 'upgrader_process_complete' => $pre_hook );
	}
	$ob_db          = new RAN_WP_Branch_Updater_WordPressDatabase();
	$ob_db->inserts = array( 1 );
	$ob_db->deletes = array( 1 );
	// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Standalone CLI child fixture models WordPress $wpdb global.
	$GLOBALS['wpdb'] = $ob_db;
	$ob_lock         = new WordPressUpdaterLock();
	$ob_target       = new BranchTarget( $ob_type, 'demo', $ob_action, 'demo', 'update' === $ob_action ? ( 'plugin' === $ob_type ? 'demo/demo.php' : 'demo' ) : null );
	$ob_zip          = $make_zip( 'plugin' === $ob_type ? $plugin_zip : $theme_zip() );
	$ob_host         = new class( $ob_zip, $ob_target, $root, $ob_lock, $ob_mode ) implements BranchHost {
		public ?FailureReason $last_reason = null;
		public ?string $last_detail        = null;
		public function __construct(
			private string $zip,
			private BranchTarget $target,
			private string $root,
			private WordPressUpdaterLock $lock,
			private string $mode
		) {}
		public function acquire_archive(): PreparedArchive {
			$provider = new GitHubFixtureProvider( $this->zip, 'abc123' );
			return PreparedArchive::download_and_validate( $provider->resolved_ref(), $provider->acquire(), $this->target, $this->root . '/custody' );
		}
		public function verify_current_head(): void {}
		public function read_target( string $phase ): ?array {
			if ( 'install' === $this->target->operation && 'installed' !== $phase ) {
				return null;
			}
			// In noop mode the package version on disk is unchanged across commits (1.2.3 == archive 1.2.3) so postcondition alone cannot detect a skipped update.
			$version = 'noop' === $this->mode ? '1.2.3' : ( 'installed' === $phase ? '1.2.3' : '1.0.0' );
			return array(
				'identifier' => 'plugin' === $this->target->package_type ? 'demo/demo.php' : 'demo',
				'version'    => $version,
				'active'     => false,
			);
		}
		public function assert_mutation_allowed(): void {}
		public function adopt_managed( string $identifier ): bool {
			unset( $identifier );
			return true;
		}
		public function with_lock( callable $operation ): mixed {
			return $this->lock->run( $operation );
		}
		public function record_resolved_ref( string $ref ): void {
			unset( $ref );
		}
		public function mark_mutation_started(): void {}
		public function finish( Outcome|string $outcome, ?FailureReason $reason = null, ?string $detail = null, bool $cleanup_failed = false ): void {
			unset( $outcome, $cleanup_failed );
			$this->last_reason = $reason;
			$this->last_detail = $detail;
		}
	};
	$notices         = 0;
	// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Count any E_NOTICE or E_DEPRECATED emitted during skin assignment and output-buffer cleanup.
	set_error_handler(
		static function () use ( &$notices ): bool {
			++$notices;
			return true;
		}
	);
	set_time_limit( 3 );
	$ob_out = ( new BranchDeploymentRunner( new WordPressCorePackageExecutor(), ABSPATH . '.maintenance', static fn (): string => $root . '/absent' ) )->run( $ob_target, $ob_host );
	restore_error_handler();
	$delete_queries = 0;
	foreach ( $ob_db->queries as $sql ) {
		if ( str_starts_with( $sql, 'DELETE' ) ) {
			++$delete_queries;
		}
	}
	$remaining_upgrader_filters = 0;
	foreach ( array( 'upgrader_source_selection', 'upgrader_post_install', 'upgrader_clear_destination' ) as $check_hook ) {
		foreach ( RAN_WP_Branch_Updater_WordPressState::$filters_by_priority[ $check_hook ] ?? array() as $callbacks ) {
			$remaining_upgrader_filters += count( $callbacks );
		}
	}
	$theme_cache_args_after = RAN_WP_Branch_Updater_WordPressState::$action_args['upgrader_process_complete'][9]['wp_clean_themes_cache'] ?? -1;
	$theme_cache_remaining  = in_array( 'wp_clean_themes_cache', RAN_WP_Branch_Updater_WordPressState::$actions['upgrader_process_complete'][9] ?? array(), true ) ? 1 : 0;
	$peak                   = is_int( $GLOBALS['ran_wp_branch_updater_ob_peak'] ?? null ) ? $GLOBALS['ran_wp_branch_updater_ob_peak'] : -1;
	$after_level            = ob_get_level();
	$leftovers              = glob( $root . '/custody/*' );
	$summary                = implode(
		',',
		array(
			$ob_out instanceof Outcome ? $ob_out->value : $ob_out,
			$peak - $after_level,
			$notices,
			$delete_queries,
			is_array( $leftovers ) && array() !== $leftovers ? 1 : 0,
			$remaining_upgrader_filters,
			$theme_cache_remaining,
			$theme_cache_args_after,
			null !== $ob_host->last_reason ? $ob_host->last_reason->value : '-',
			$ob_host->last_detail ?? '-',
		)
	);
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Persist child OB-cleanup summary before non-removable buffer prevents stdout flush.
	file_put_contents( $report_path, $summary );
	foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST ) as $entry ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir, WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove child fixture tree.
		$entry->isDir() ? rmdir( $entry->getPathname() ) : unlink( $entry->getPathname() );
	}
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove child fixture root.
	rmdir( $root );
	return;
}
if ( isset( $cli_args[1] ) && is_string( $cli_args[1] ) && str_starts_with( $cli_args[1], '--fatal-probe=' ) ) {
	$probe_mode        = substr( $cli_args[1], strlen( '--fatal-probe=' ) );
	$report_path       = is_string( $cli_args[2] ?? null ) ? $cli_args[2] : '';
	$probe_db          = new RAN_WP_Branch_Updater_WordPressDatabase();
	$probe_db->inserts = array( 1 );
	$probe_db->deletes = array( 1 );
	// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Standalone CLI child fixture models WordPress $wpdb global.
	$GLOBALS['wpdb']                     = $probe_db;
	$probe_lock                          = new WordPressUpdaterLock();
	$probe_upgrader                      = new RAN_WP_Branch_Updater_FatalUpgrader();
	$probe_upgrader->restore_should_fail = ( 'fail' === $probe_mode );
	$probe_upgrader->restore_should_exit = ( 'mid_finalize' === $probe_mode );
	$probe_upgrader->delete_should_exit  = ( 'mid_delete' === $probe_mode );
	$probe_live_dir                      = WP_PLUGIN_DIR . '/demo';
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create synthetic live plugin directory for missing-target and shutdown probes.
	mkdir( $probe_live_dir, 0700, true );
	register_shutdown_function(
		static function () use ( $probe_upgrader, $probe_db, $report_path, $root ): void {
			RAN_WP_Branch_Updater_WordPressState::run_action_hook( 'shutdown' );
			$delete_queries = 0;
			foreach ( $probe_db->queries as $sql ) {
				if ( str_starts_with( $sql, 'DELETE' ) ) {
					++$delete_queries;
				}
			}
			$remaining_custody = glob( $root . '/custody/*' );
			$summary           = implode(
				',',
				array(
					$probe_upgrader->restore_calls,
					$probe_upgrader->delete_calls,
					is_file( ABSPATH . '.maintenance' ) ? 1 : 0,
					is_array( $remaining_custody ) && array() !== $remaining_custody ? 1 : 0,
					$delete_queries,
					implode( '>', $probe_upgrader->events ),
				)
			);
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Persist child shutdown summary for parent assertion.
			file_put_contents( $report_path, $summary );
			foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST ) as $entry ) {
				if ( $entry->isDir() ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove child fixture directories.
					rmdir( $entry->getPathname() );
				} else {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove child fixture files.
					unlink( $entry->getPathname() );
				}
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove child fixture root.
			rmdir( $root );
		}
	);
	$probe_target = new BranchTarget( 'plugin', 'demo', 'update', 'demo', 'demo/demo.php' );
	$probe_zip    = $make_zip( $plugin_zip );
	$probe_exec   = new WordPressCorePackageExecutor(
		static function ( string $action, string $type, string $archive_path ) use ( $probe_upgrader, $probe_mode, $probe_live_dir, $admit_source ): mixed {
			unset( $action, $type );
			$extra = array( 'plugin' => 'demo/demo.php' );
			$pre   = RAN_WP_Branch_Updater_WordPressState::$filters['upgrader_pre_download'] ?? null;
			if ( is_callable( $pre ) ) {
				$pre( false, $archive_path, $probe_upgrader, $extra );
			}
			$admit_source( $probe_upgrader, $extra );
			// Simulate WordPress Core scheduling delete_temp_backup at shutdown:100 after move_to_temp_backup_dir().
			RAN_WP_Branch_Updater_WordPressState::$actions['shutdown'][100][] = array( $probe_upgrader, 'delete_temp_backup' );
			if ( 'mid_delete' === $probe_mode ) {
				// Simulate a healthy update that completes and only dies during best-effort delete_temp_backup() cleanup.
				foreach ( RAN_WP_Branch_Updater_WordPressState::$actions['upgrader_process_complete'][100] ?? array() as $collector ) {
					$collector(
						$probe_upgrader,
						array(
							'type'    => 'plugin',
							'action'  => 'update',
							'bulk'    => true,
							'plugins' => array( 'demo/demo.php' ),
						)
					);
				}
				return true;
			}
			if ( 'mid_finalize' === $probe_mode ) {
				// Simulate bulk_upgrade() returning WP_Error after clearing .maintenance and scheduling shutdown:10 restore, then crashing mid-restore inside finalize_temp_backup().
				RAN_WP_Branch_Updater_WordPressState::$actions['shutdown'][10][] = array( $probe_upgrader, 'restore_temp_backup' );
				$probe_upgrader->seed_temp_backups(
					array(
						array(
							'slug' => 'demo',
							'src'  => WP_PLUGIN_DIR,
							'dir'  => 'plugins',
						),
					)
				);
				return new WP_Error( 'copy_failed', 'simulated copy failure before mid-restore crash' );
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Simulate WordPress enabling .maintenance before abrupt termination.
			file_put_contents( ABSPATH . '.maintenance', '<?php $upgrading = ' . time() . ';' );
			if ( 'missing_target' === $probe_mode ) {
				// Simulate crash after Core moved the live plugin directory away but before appending $temp_backups[].
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Simulate live plugin directory already moved before temp_backups[] push.
				rmdir( $probe_live_dir );
				exit( 1 );
			}
			$probe_upgrader->seed_temp_backups(
				array(
					array(
						'slug' => 'demo',
						'src'  => WP_PLUGIN_DIR,
						'dir'  => 'plugins',
					),
				)
			);
			if ( 'timeout' === $probe_mode ) {
				// Trigger a genuine PHP engine max_execution_time fatal error (CPU-bound so Linux ITIMER_PROF fires reliably in 1s).
				set_time_limit( 1 );
				$digest = 'spin';
				for ( $spin = 0; $spin < 100000000; ++$spin ) {
					$digest = hash( 'sha256', $digest );
				}
				exit( 0 === strlen( $digest ) ? 0 : 1 );
			}
			exit( 1 );
		}
	);
	$probe_host   = new class( $probe_zip, $probe_target, $root, $probe_lock ) implements BranchHost {
		public function __construct(
			private string $zip,
			private BranchTarget $target,
			private string $root,
			private WordPressUpdaterLock $lock
		) {}
		public function acquire_archive(): PreparedArchive {
			$provider = new GitHubFixtureProvider( $this->zip, 'abc123' );
			return PreparedArchive::download_and_validate( $provider->resolved_ref(), $provider->acquire(), $this->target, $this->root . '/custody' );
		}
		public function verify_current_head(): void {}
		public function read_target( string $phase ): array {
			unset( $phase );
			return array(
				'identifier' => 'demo/demo.php',
				'version'    => '1.0.0',
				'active'     => true,
			);
		}
		public function assert_mutation_allowed(): void {}
		public function adopt_managed( string $identifier ): bool {
			unset( $identifier );
			return true;
		}
		public function with_lock( callable $operation ): mixed {
			return $this->lock->run( $operation );
		}
		public function record_resolved_ref( string $ref ): void {
			unset( $ref );
		}
		public function mark_mutation_started(): void {}
		public function finish( Outcome|string $outcome, ?FailureReason $reason = null, ?string $detail = null, bool $cleanup_failed = false ): void {
			unset( $outcome, $reason, $detail, $cleanup_failed );
		}
	};
	( new BranchDeploymentRunner( $probe_exec, ABSPATH . '.maintenance', static fn (): string => $root . '/plugins/demo' ) )->run( $probe_target, $probe_host );
	return;
}

// 1. WordPress Core execution results and closed UPGRADER_ERROR_CODES screening.
$secret       = '/var/www/private/wp-content/upgrade/' . hash( 'sha256', 'x' ) . ' https://user:token@example.test';
$run          = static function ( mixed $outcome, string $type = 'plugin', string $method = 'install_plugin' ) use ( $prepared, $plugin_zip, $theme_zip ): CorePackageExecutionResult {
	[, $artifact] = $prepared( $type, 'plugin' === $type ? $plugin_zip : $theme_zip() );
	$executor     = new WordPressCorePackageExecutor(
		static function () use ( $outcome ): mixed {
			if ( $outcome instanceof Throwable ) {
				throw $outcome;
			}
			return $outcome;
		}
	);
	try {
		return $executor->{$method}( $artifact, 'demo', 'demo' );
	} finally {
		$artifact->cleanup();
	}
};
$expectations = array(
	'allow-listed upgrader code'     => array( new WP_Error( 'copy_failed', $secret ), FailureReason::CORE_WORDPRESS_FAILED, 'copy_failed' ),
	'foreign upgrader code'          => array( new WP_Error( 'vendor_specific_code', $secret ), FailureReason::CORE_WORDPRESS_FAILED, null ),
	'code that looks like a secret'  => array( new WP_Error( 'api_key_rejected', $secret ), FailureReason::CORE_WORDPRESS_FAILED, null ),
	'upgrader code with a path'      => array( new WP_Error( '/var/www/copy_failed', $secret ), FailureReason::CORE_WORDPRESS_FAILED, null ),
	'own source failure'             => array( new WP_Error( 'ran_branch_deployment_invalid_package_source', '', 'move_failed' ), FailureReason::CORE_WORDPRESS_FAILED, 'move_failed' ),
	'own source filesystem refused'  => array( new WP_Error( 'ran_branch_deployment_invalid_package_source', '', 'filesystem_unsupported' ), FailureReason::FILESYSTEM_UNSUPPORTED, null ),
	'own source failure with a path' => array( new WP_Error( 'ran_branch_deployment_invalid_package_source', '', '/etc/passwd' ), FailureReason::CORE_WORDPRESS_FAILED, null ),
	'refusal'                        => array( false, FailureReason::CORE_WORDPRESS_REFUSED, null ),
	'exception'                      => array( new RuntimeException( $secret ), FailureReason::CORE_WORDPRESS_UNCERTAIN, 'exception' ),
	'fatal error'                    => array( new Error( $secret ), FailureReason::CORE_WORDPRESS_UNCERTAIN, 'php_error' ),
);
foreach ( $expectations as $label => [$outcome, $failure, $detail] ) {
	$result = $run( $outcome );
	$assert( $failure === $result->get_failure() && $detail === $result->get_detail(), $label . ': core failure ' . $failure->value . ' keeps only its closed detail' );
}

// 2. Request validation, slug/identifier guards, and O(1) stat vs upgrader_pre_download digest handoff.
[, $artifact] = $prepared( 'plugin', $plugin_zip );
$core         = new WordPressCorePackageExecutor( static fn (): bool => true );
$before       = RAN_WP_Branch_Updater_WordPressState::$hook_calls;
foreach ( array( 'bad/slug', '.hidden', '-demo', '_demo', 'demo.', 'con', 'NUL.txt', 'com1', '../demo', '..', 'demo space', 'demo%20', str_repeat( 'a', 192 ) ) as $invalid_slug ) {
	foreach ( array(
		$core->install_plugin( $artifact, $invalid_slug, 'demo' ),
		$core->install_theme( $artifact, $invalid_slug, 'demo' ),
		$core->update_plugin( $artifact, $invalid_slug, 'demo', 'demo/demo.php' ),
		$core->update_theme( $artifact, $invalid_slug, 'demo', 'demo' ),
	) as $result ) {
		$assert( FailureReason::CORE_INVALID_REQUEST === $result->get_failure() && 'input_invalid' === $result->get_detail(), 'invalid slug is input_invalid: ' . $invalid_slug );
	}
}
$assert( RAN_WP_Branch_Updater_WordPressState::$hook_calls === $before, 'invalid package slugs refuse before WordPress hook registration' );
foreach ( array( '.git', 'packages/.git', 'packages/.GIT/demo', '.svn', 'a/.hg/b', 'a/.bzr' ) as $vcs_subdir ) {
	foreach ( array(
		$core->install_plugin( $artifact, 'demo', $vcs_subdir ),
		$core->install_theme( $artifact, 'demo', $vcs_subdir ),
		$core->update_plugin( $artifact, 'demo', $vcs_subdir, 'demo/demo.php' ),
		$core->update_theme( $artifact, 'demo', $vcs_subdir, 'demo' ),
	) as $vcs_subdir_result ) {
		$assert( FailureReason::CORE_INVALID_REQUEST === $vcs_subdir_result->get_failure() && 'input_invalid' === $vcs_subdir_result->get_detail(), 'VCS-marker subdirectory is input_invalid: ' . $vcs_subdir );
	}
}
$assert( RAN_WP_Branch_Updater_WordPressState::$hook_calls === $before, 'VCS-marker subdirectories refuse before WordPress hook registration' );
foreach ( array( 'other/demo.php', 'Demo/demo.php' ) as $identifier ) {
	$result = $core->update_plugin( $artifact, 'demo', 'demo', $identifier );
	$assert( FailureReason::CORE_INVALID_REQUEST === $result->get_failure() && 'identifier_mismatch' === $result->get_detail(), 'mismatched plugin identifier is identifier_mismatch' );
}
$result = $core->update_plugin( $artifact, 'demo', 'demo', 'x/demo/demo.php' );
$assert( FailureReason::CORE_INVALID_REQUEST === $result->get_failure() && 'input_invalid' === $result->get_detail(), 'nested plugin identifier is input_invalid' );
foreach ( array( 'other', 'Demo', 'x/demo' ) as $identifier ) {
	$result = $core->update_theme( $artifact, 'demo', 'demo', $identifier );
	$assert( FailureReason::CORE_INVALID_REQUEST === $result->get_failure() && 'identifier_mismatch' === $result->get_detail(), 'mismatched theme identifier is identifier_mismatch' );
}
$assert( RAN_WP_Branch_Updater_WordPressState::$hook_calls === $before, 'mismatched updates refuse before hook registration' );

// Mode drift caught in O(1) validate_inputs(); cleaned archive caught in O(1) validate_inputs().
$archive_path = $artifact->get_path();
// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Change mode to break custody.
chmod( $archive_path, 0644 );
$result = $core->install_plugin( $artifact, 'demo', 'demo' );
$assert( FailureReason::CORE_INVALID_REQUEST === $result->get_failure() && 'archive_changed_identity' === $result->get_detail(), 'mode drift preserves archive_changed_identity' );
// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Clean up tampered fixture.
unlink( $archive_path );

[, $cleaned_art] = $prepared( 'plugin', $plugin_zip );
$cleaned_art->cleanup();
$result = $core->install_plugin( $cleaned_art, 'demo', 'demo' );
$assert( FailureReason::CORE_INVALID_REQUEST === $result->get_failure() && 'archive_changed_cleaned' === $result->get_detail(), 'cleaned archive preserves archive_changed_cleaned' );

// In-place digest tamper (preserving size, inode, mode) is caught at upgrader_pre_download handoff cleanly (without throwing across hook dispatch).
foreach ( array( 'install', 'update' ) as $pre_download_action ) {
	[, $pre_download_artifact]                             = $prepared( 'plugin', $plugin_zip );
	$pre_download_path                                     = $pre_download_artifact->get_path();
	RAN_WP_Branch_Updater_WordPressState::$current_filters = array();
	RAN_WP_Branch_Updater_WordPressState::$maintenance     = false;
	$hook_reply            = null;
	$pre_download_executor = new WordPressCorePackageExecutor(
		static function ( string $action, string $type, string $archive_path ) use ( $pre_download_path, &$hook_reply ): mixed {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Rewrite bytes in place right before upgrader_pre_download runs.
			file_put_contents( $pre_download_path, str_repeat( 'y', (int) filesize( $pre_download_path ) ) );
			$filter = RAN_WP_Branch_Updater_WordPressState::$filters['upgrader_pre_download'] ?? null;
			if ( ! is_callable( $filter ) ) {
				throw new RuntimeException( 'Expected upgrader_pre_download filter to be registered.' );
			}
			$extra = array(
				'type'   => $type,
				'action' => $action,
			);
			if ( 'update' === $action ) {
				$extra['plugin'] = 'demo/demo.php';
			}
			RAN_WP_Branch_Updater_WordPressState::$maintenance       = true;
			RAN_WP_Branch_Updater_WordPressState::$current_filters[] = 'upgrader_pre_download';
			$hook_reply = $filter( false, $archive_path, null, $extra );
			array_pop( RAN_WP_Branch_Updater_WordPressState::$current_filters );
			RAN_WP_Branch_Updater_WordPressState::$maintenance = false;
			return $hook_reply;
		}
	);
	$pre_download_result   = 'install' === $pre_download_action
		? $pre_download_executor->install_plugin( $pre_download_artifact, 'demo', 'demo' )
		: $pre_download_executor->update_plugin( $pre_download_artifact, 'demo', 'demo', 'demo/demo.php' );
	$assert(
		$hook_reply instanceof WP_Error && 'ran_branch_deployment_archive_custody_changed' === $hook_reply->get_error_code(),
		'pre_download_filter (' . $pre_download_action . ') returns a closed WP_Error instead of throwing across hook dispatch'
	);
	$assert(
		array() === RAN_WP_Branch_Updater_WordPressState::active_filters() && ! RAN_WP_Branch_Updater_WordPressState::in_maintenance(),
		'pre_download_filter (' . $pre_download_action . ') unwinds hook stack cleanly'
	);
	$assert(
		FailureReason::CORE_INVALID_REQUEST === $pre_download_result->get_failure() && 'archive_changed_digest' === $pre_download_result->get_detail(),
		'upgrader_pre_download handoff (' . $pre_download_action . ') catches in-place digest tamper as archive_changed_digest'
	);
	// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Clean up tampered fixture archive.
	unlink( $pre_download_path );
}

// 3. Non-PreparedArchive PreparedPackageArtifact header fallback (Booster release & extension callers).
$dir_style_zip = $make_zip( array( 'repository/demo/style.css/' => "/*\nTheme Name: Demo\nTemplate: parent\n*/\n" ) );
$raw_artifact  = static function ( string $path ): PreparedPackageArtifact {
	return new class( $path ) implements PreparedPackageArtifact {
		public function __construct( private string $path ) {}
		public function get_path(): string {
			return $this->path;
		}
		public function get_expected_version(): string {
			return '1.2.3';
		}
		public function assert_unchanged(): void {}
	};
};
$before        = RAN_WP_Branch_Updater_WordPressState::$hook_calls;
foreach ( array(
	$core->install_theme( $raw_artifact( $dir_style_zip ), 'demo', 'demo' ),
	$core->update_theme( $raw_artifact( $dir_style_zip ), 'demo', 'demo', 'demo' ),
) as $dir_style_result ) {
	$assert( FailureReason::CORE_INVALID_REQUEST === $dir_style_result->get_failure() && 'theme_archive_invalid' === $dir_style_result->get_detail(), 'directory-entry style.css rejects as theme_archive_invalid on non-PreparedArchive fallback' );
}
$assert( RAN_WP_Branch_Updater_WordPressState::$hook_calls === $before, 'directory-entry refusal precedes hook registration' );

// ArchiveValidator rejects duplicate/control-char Template headers up front; PreparedArchive carries valid Template for pre-lock preflight.
foreach ( array(
	'duplicate template'         => "Template: parent-a\nTemplate: parent-b\n",
	'unicode format in template' => "Template: parent\u{200B}\n",
) as $bad_tpl_label => $bad_tpl ) {
	$bad_tpl_err = null;
	try {
		$prepared( 'theme', $theme_zip( $bad_tpl ) );
	} catch ( BranchFailure $e ) {
		$bad_tpl_err = $e;
	}
	$assert(
		$bad_tpl_err instanceof BranchFailure && FailureReason::HEADER_UNREADABLE === $bad_tpl_err->reason && 'Template' === $bad_tpl_err->detail,
		'ArchiveValidator rejects ' . $bad_tpl_label . ' with HEADER_UNREADABLE:Template'
	);
	// And non-PreparedArchive callers still get rejected by WordPressCorePackageExecutor header fallback.
	$fallback_zip = $make_zip( $theme_zip( $bad_tpl ) );
	$fallback_res = $core->install_theme( $raw_artifact( $fallback_zip ), 'demo', 'demo' );
	$assert( FailureReason::CORE_INVALID_REQUEST === $fallback_res->get_failure() && 'theme_archive_invalid' === $fallback_res->get_detail(), 'non-PreparedArchive fallback still rejects ' . $bad_tpl_label );
}

// Valid Template headers whose parent cannot be verified (wp_get_theme undefined) or invalid slug fail in pre-lock preflight directly via BranchDeploymentRunner!
foreach ( array(
	'parent is itself'               => array( "Template: demo\n", 'theme_parent_invalid' ),
	'parent is itself in other case' => array( "Template: Demo\n", 'theme_parent_invalid' ),
	'parent unknown'                 => array( "Template: parent\n", 'theme_parent_invalid' ),
	'parent zero preserved'          => array( "Template:0\n", 'theme_parent_invalid' ),
	'invalid parent'                 => array( "Template: bad/parent\n", 'theme_archive_invalid' ),
) as $label => [$template, $expected_detail] ) {
	[$theme_target, $theme_art] = $prepared( 'theme', $theme_zip( $template ) );
	$preflight_host             = new class( $theme_art ) implements BranchHost {
		public int $locks               = 0;
		public int $fences              = 0;
		public Outcome|string|null $out = null;
		public ?FailureReason $reason   = null;
		public ?string $detail          = null;
		public function __construct( private PreparedArchive $art ) {}
		public function acquire_archive(): PreparedArchive {
			return $this->art;
		}
		public function verify_current_head(): void {}
		public function read_target( string $phase ): ?array {
			unset( $phase );
			return null;
		}
		public function assert_mutation_allowed(): void {}
		public function adopt_managed( string $identifier ): bool {
			unset( $identifier );
			return true;
		}
		public function with_lock( callable $operation ): mixed {
			++$this->locks;
			return $operation();
		}
		public function record_resolved_ref( string $ref ): void {
			unset( $ref );
		}
		public function mark_mutation_started(): void {
			++$this->fences;
		}
		public function finish( Outcome|string $outcome, ?FailureReason $reason = null, ?string $detail = null, bool $cleanup_failed = false ): void {
			unset( $cleanup_failed );
			$this->out    = $outcome;
			$this->reason = $reason;
			$this->detail = $detail;
		}
	};
	$runner_out                 = ( new BranchDeploymentRunner( $core, $root . '/.maintenance-absent', static fn (): string => $root . '/missing-theme' ) )->run( $theme_target, $preflight_host );
	$assert(
		Outcome::PREFLIGHT_FAILED === $runner_out
			&& 0 === $preflight_host->locks
			&& 0 === $preflight_host->fences
			&& FailureReason::CORE_INVALID_REQUEST === $preflight_host->reason
			&& $expected_detail === $preflight_host->detail,
		'BranchDeploymentRunner pre-lock preflight rejects theme (' . $label . ') with ' . $expected_detail . ' before lock or fence'
	);
}

// 4. Verify WordPressUpdaterLock helpers, contention reasons, and ambiguous failures.
$assert( ! method_exists( WordPressUpdaterLock::class, 'try_acquire_without_reclaim' ), 'dead try_acquire_without_reclaim() is removed' );
$now = time();
$assert( WordPressUpdaterLock::token_timestamp( (string) $now ) === $now, 'token_timestamp() parses integer timestamp' );
$assert( WordPressUpdaterLock::token_timestamp( $now . '.' . str_repeat( '0', 27 ) ) === $now, 'token_timestamp() parses fractional timestamp' );
$assert( null === WordPressUpdaterLock::token_timestamp( '9223372036854775808' ), 'token_timestamp() rejects int64 overflow' );
$assert( null === WordPressUpdaterLock::token_timestamp( '0' . $now ), 'token_timestamp() rejects leading zero' );
$assert( WordPressUpdaterLock::is_live_token( (string) $now, $now ) && ! WordPressUpdaterLock::is_live_token( (string) ( $now - 3600 ), $now ), 'is_live_token() enforces 3600s timeout' );

$database = new RAN_WP_Branch_Updater_WordPressDatabase();
// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Standalone CLI fixture models WordPress $wpdb global.
$wpdb  = $database;
$stale = (string) ( time() - 7200 );

$subclass         = new class() extends WordPressUpdaterLock {
	public function exposed_read_lock_value(): ?string {
		return $this->read_lock_value();
	}
};
$database->stored = array( '12345.' . str_repeat( '1', 27 ) );
$assert( '12345.' . str_repeat( '1', 27 ) === $subclass->exposed_read_lock_value(), 'protected read_lock_value() is accessible to Booster subclasses' );

foreach ( array(
	'live token'            => array( array( (string) time() ), array( 0 ), array(), FailureReason::LOCK_HELD ),
	'max int64 token'       => array( array( (string) PHP_INT_MAX ), array( 0 ), array(), FailureReason::LOCK_HELD ),
	'malformed token'       => array( array( 'abc' ), array( 0 ), array(), FailureReason::LOCK_TOKEN_INVALID ),
	'int64 overflow token'  => array( array( '9223372036854775808' ), array( 0 ), array(), FailureReason::LOCK_TOKEN_INVALID ),
	'stale release failed'  => array( array( $stale, $stale, $stale, $stale ), array( 0, 0, 0 ), array( 0, 0, 0 ), FailureReason::LOCK_STALE_RELEASE_FAIL ),
	'stale reinsert failed' => array( array( $stale, $stale, $stale, $stale ), array( 0, 0, 0, 0, 0, 0 ), array( 1, 1, 1 ), FailureReason::LOCK_STALE_REINSERT_FAIL ),
) as $label => [$stored, $inserts, $deletes, $expected_reason] ) {
	$database->stored      = $stored;
	$database->core_stored = array();
	$database->inserts     = $inserts;
	$database->deletes     = $deletes;
	try {
		( new WordPressUpdaterLock() )->acquire();
		$assert( false, 'contention must refuse: ' . $label );
	} catch ( BranchFailure $failure ) {
		$assert( ! $failure->ambiguous && $expected_reason === $failure->reason && 'WordPress updater is already running.' === $failure->getMessage(), 'updater lock ' . $label );
	}
}

// Live or malformed core_updater.lock blocks acquisition with CORE_LOCK_HELD / CORE_LOCK_INVALID before any insert, and surfaces through BranchDeploymentRunner::run() as LOCK_UNAVAILABLE with zero mutation fences.
foreach ( array(
	'live core lock'    => array( (string) time(), FailureReason::CORE_LOCK_HELD ),
	'corrupt core lock' => array( 'not-a-token', FailureReason::CORE_LOCK_INVALID ),
) as $label => [ $core_value, $expected_reason ] ) {
	$database->stored      = array();
	$database->core_stored = array( $core_value );
	$database->inserts     = array();
	$database->deletes     = array();
	try {
		( new WordPressUpdaterLock() )->acquire();
		$assert( false, 'core_updater.lock must refuse: ' . $label );
	} catch ( BranchFailure $failure ) {
		$assert( ! $failure->ambiguous && $expected_reason === $failure->reason && 'WordPress updater is already running.' === $failure->getMessage(), 'updater lock ' . $label );
	}
	// Verify the same refusal through the public BranchDeploymentRunner::run() entrypoint.
	$database->stored      = array();
	$database->core_stored = array( $core_value );
	$database->inserts     = array();
	$database->deletes     = array();
	$core_lock_target      = new BranchTarget( 'plugin', 'demo', 'update', 'demo', 'demo/demo.php' );
	$core_lock_zip         = $make_zip( $plugin_zip );
	$core_lock_host        = new class( $core_lock_zip, $core_lock_target, $root ) implements BranchHost {
		public int $fences              = 0;
		public Outcome|string|null $out = null;
		public ?FailureReason $reason   = null;
		public function __construct( private string $zip, private BranchTarget $target, private string $root ) {}
		public function acquire_archive(): PreparedArchive {
			$provider = new GitHubFixtureProvider( $this->zip, 'abc123' );
			return PreparedArchive::download_and_validate( $provider->resolved_ref(), $provider->acquire(), $this->target, $this->root . '/custody' );
		}
		public function verify_current_head(): void {}
		public function read_target( string $phase ): array {
			unset( $phase );
			return array(
				'identifier' => 'demo/demo.php',
				'version'    => '1.0.0',
				'active'     => false,
			);
		}
		public function assert_mutation_allowed(): void {}
		public function adopt_managed( string $identifier ): bool {
			unset( $identifier );
			return true;
		}
		public function with_lock( callable $operation ): mixed {
			return ( new WordPressUpdaterLock() )->run( $operation );
		}
		public function record_resolved_ref( string $ref ): void {
			unset( $ref );
		}
		public function mark_mutation_started(): void {
			++$this->fences;
		}
		public function finish( Outcome|string $outcome, ?FailureReason $reason = null, ?string $detail = null, bool $cleanup_failed = false ): void {
			unset( $detail, $cleanup_failed );
			$this->out    = $outcome;
			$this->reason = $reason;
		}
	};
	$core_lock_out         = ( new BranchDeploymentRunner( new WordPressCorePackageExecutor( static fn (): bool => true ), $root . '/.maintenance-absent', static fn (): string => $root . '/plugins/demo' ) )->run( $core_lock_target, $core_lock_host );
	$assert(
		Outcome::LOCK_UNAVAILABLE === $core_lock_out
			&& Outcome::LOCK_UNAVAILABLE === $core_lock_host->out
			&& $expected_reason === $core_lock_host->reason
			&& 0 === $core_lock_host->fences,
		'public runner reports LOCK_UNAVAILABLE with ' . $expected_reason->value . ' and zero mutation fences: ' . $label
	);
}
$database->core_stored = array();

// Lost lock ownership -> ambiguous BranchFailure(LOCK_RELEASE); DB error -> ambiguous BranchFailure(LOCK_STORAGE).
$primary           = new RuntimeException( 'Primary fixture failure.' );
$database->inserts = array( 1 );
$database->deletes = array( 0 );
$caught            = false;
try {
	( new WordPressUpdaterLock() )->run(
		static function () use ( $primary ): void {
			throw $primary;
		}
	);
} catch ( BranchFailure $failure ) {
	$caught = true;
	$assert( $failure->ambiguous && FailureReason::LOCK_RELEASE === $failure->reason && $failure->getPrevious() === $primary, 'lost lock ownership throws ambiguous BranchFailure(LOCK_RELEASE) keeping primary cause' );
}
$assert( $caught, 'lost lock ownership must escape' );

$database->inserts = array( 1 );
$database->deletes = array( false );
$caught            = false;
try {
	( new WordPressUpdaterLock() )->run(
		static function () use ( $primary ): void {
			throw $primary;
		}
	);
} catch ( BranchFailure $failure ) {
	$caught = true;
	$assert( $failure->ambiguous && FailureReason::LOCK_STORAGE === $failure->reason && $failure->getPrevious() === $primary, 'storage failure during release preserves ambiguous BranchFailure(LOCK_STORAGE)' );
}
$assert( $caught, 'storage failure during release must escape' );

// 5. Step 3 hardening: pre_download/pre_unzip hijack refusal, pre_unzip digest check, transient detach, scoped auto-update, and opt-in VCS filter.
[, $harden_art] = $prepared( 'plugin', $plugin_zip, 'update' );
$harden_path    = $harden_art->get_path();
try {
	// Foreign non-false upgrader_pre_download reply -> unverified_pre_download_result.
	$hijack_dl_exec = new WordPressCorePackageExecutor(
		static function ( string $action, string $type, string $archive_path ): mixed {
			$pre = RAN_WP_Branch_Updater_WordPressState::$filters['upgrader_pre_download'] ?? null;
			return is_callable( $pre ) ? $pre(
				'/tmp/foreign.zip',
				$archive_path,
				null,
				array(
					'type'   => $type,
					'action' => $action,
					'plugin' => 'demo/demo.php',
				)
			) : null;
		}
	);
	$hijack_dl_res  = $hijack_dl_exec->update_plugin( $harden_art, 'demo', 'demo', 'demo/demo.php' );
	$assert( FailureReason::CORE_INVALID_REQUEST === $hijack_dl_res->get_failure() && 'unverified_pre_download_result' === $hijack_dl_res->get_detail(), 'foreign pre_download reply fails with unverified_pre_download_result' );

	// Foreign non-null pre_unzip_file reply -> unverified_pre_unzip_result.
	$hijack_uz_exec = new WordPressCorePackageExecutor(
		static function ( string $action, string $type, string $archive_path ): mixed {
			unset( $action, $type );
			$uz = RAN_WP_Branch_Updater_WordPressState::$filters['pre_unzip_file'] ?? null;
			return is_callable( $uz ) ? $uz( true, $archive_path ) : null;
		}
	);
	$hijack_uz_res  = $hijack_uz_exec->update_plugin( $harden_art, 'demo', 'demo', 'demo/demo.php' );
	$assert( FailureReason::CORE_INVALID_REQUEST === $hijack_uz_res->get_failure() && 'unverified_pre_unzip_result' === $hijack_uz_res->get_detail(), 'foreign pre_unzip_file bypass fails with unverified_pre_unzip_result' );

	// Transient filter clones without mutating cached transient and detaches on pre_download handoff; async_update_translation is suppressed; retired automatic-updater hooks are never registered.
	$transient_observed = false;
	$transient_detached = false;
	$translations_off   = false;
	$no_auto_hooks      = false;
	$scope_exec         = new WordPressCorePackageExecutor(
		static function ( string $action, string $type, string $archive_path ) use ( &$transient_observed, &$transient_detached, &$translations_off, &$no_auto_hooks ): mixed {
			unset( $action, $type );
			$no_auto_hooks = ! isset( RAN_WP_Branch_Updater_WordPressState::$filters['automatic_updater_disabled'] )
				&& ! isset( RAN_WP_Branch_Updater_WordPressState::$filters['auto_update_plugin'] )
				&& ! isset( RAN_WP_Branch_Updater_WordPressState::$filters['automatic_updates_is_vcs_checkout'] )
				&& ! isset( RAN_WP_Branch_Updater_WordPressState::$filters['wp_doing_cron'] );
			$tf            = RAN_WP_Branch_Updater_WordPressState::$filters['site_transient_update_plugins'] ?? null;
			if ( is_callable( $tf ) ) {
				$cached             = (object) array( 'response' => array( 'other/other.php' => (object) array( 'new_version' => '9.0.0' ) ) );
				$filtered           = $tf( $cached );
				$transient_observed = $filtered !== $cached && isset( $filtered->response['demo/demo.php'], $filtered->response['other/other.php'] ) && ! isset( $cached->response['demo/demo.php'] );
			}
			$tr               = RAN_WP_Branch_Updater_WordPressState::$filters['async_update_translation'] ?? null;
			$translations_off = is_callable( $tr ) && false === $tr();
			// Simulate Plugin_Upgrader::bulk_upgrade() hook_extra omitting 'type' and 'action'.
			$pre = RAN_WP_Branch_Updater_WordPressState::$filters['upgrader_pre_download'] ?? null;
			if ( is_callable( $pre ) ) {
				$pre(
					false,
					$archive_path,
					null,
					array(
						'plugin' => 'demo/demo.php',
					)
				);
			}
			$transient_detached = ! isset( RAN_WP_Branch_Updater_WordPressState::$filters['site_transient_update_plugins'] );
			// Simulate Plugin_Upgrader::bulk_upgrade() plural 'plugins' completion payload.
			foreach ( RAN_WP_Branch_Updater_WordPressState::$actions['upgrader_process_complete'][100] ?? array() as $collector ) {
				$collector(
					new stdClass(),
					array(
						'type'    => 'plugin',
						'action'  => 'update',
						'bulk'    => true,
						'plugins' => array( 'demo/demo.php' ),
					)
				);
			}
			return true;
		}
	);
	$scope_res          = $scope_exec->update_plugin( $harden_art, 'demo', 'demo', 'demo/demo.php' );
	$assert( $scope_res->is_successful() && $transient_observed && $transient_detached && $translations_off && $no_auto_hooks, 'transient clones & detaches on bulk_upgrade handoff, translations stay off, and retired auto-updater hooks never attach' );

	// unzip_file_use_ziparchive=false fails closed at BOTH pre_download_filter (blocking WP 6.5-6.9 PclZip where pre_unzip_file receives an array) and pre_unzip_file even when bulk_upgrade() still fires upgrader_process_complete on error.
	RAN_WP_Branch_Updater_WordPressState::$use_ziparchive = false;
	try {
		$no_zip_pre_dl_exec = new WordPressCorePackageExecutor(
			static function ( string $action, string $type, string $archive_path ): mixed {
				unset( $action, $type );
				$pre = RAN_WP_Branch_Updater_WordPressState::$filters['upgrader_pre_download'] ?? null;
				$err = is_callable( $pre ) ? $pre( false, $archive_path, null, array( 'plugin' => 'demo/demo.php' ) ) : null;
				foreach ( RAN_WP_Branch_Updater_WordPressState::$actions['upgrader_process_complete'][100] ?? array() as $collector ) {
					$collector(
						new stdClass(),
						array(
							'type'    => 'plugin',
							'action'  => 'update',
							'bulk'    => true,
							'plugins' => array( 'demo/demo.php' ),
						)
					);
				}
				return $err;
			}
		);
		$no_zip_pre_dl_res  = $no_zip_pre_dl_exec->update_plugin( $harden_art, 'demo', 'demo', 'demo/demo.php' );
		$assert( FailureReason::CORE_INVALID_REQUEST === $no_zip_pre_dl_res->get_failure() && 'zip_unavailable' === $no_zip_pre_dl_res->get_detail(), 'unzip_file_use_ziparchive=false fails closed at pre_download_filter with zip_unavailable' );

		$no_zip_exec = new WordPressCorePackageExecutor(
			static function ( string $action, string $type, string $archive_path ): mixed {
				unset( $action, $type );
				$uz  = RAN_WP_Branch_Updater_WordPressState::$filters['pre_unzip_file'] ?? null;
				$err = is_callable( $uz ) ? $uz( null, $archive_path ) : null;
				foreach ( RAN_WP_Branch_Updater_WordPressState::$actions['upgrader_process_complete'][100] ?? array() as $collector ) {
					$collector(
						new stdClass(),
						array(
							'type'    => 'plugin',
							'action'  => 'update',
							'bulk'    => true,
							'plugins' => array( 'demo/demo.php' ),
						)
					);
				}
				return $err;
			}
		);
		$no_zip_res  = $no_zip_exec->update_plugin( $harden_art, 'demo', 'demo', 'demo/demo.php' );
		$assert( FailureReason::CORE_INVALID_REQUEST === $no_zip_res->get_failure() && 'zip_unavailable' === $no_zip_res->get_detail(), 'unzip_file_use_ziparchive=false fails closed at pre_unzip_file with zip_unavailable even when bulk_upgrade fires completion' );
	} finally {
		RAN_WP_Branch_Updater_WordPressState::$use_ziparchive = true;
	}

	// Failed synchronous restore in finalize_temp_backup() re-enables .maintenance when bulk_upgrade() already removed it.
	$sync_fail_upgrader                      = new RAN_WP_Branch_Updater_FatalUpgrader();
	$sync_fail_upgrader->restore_should_fail = true;
	$sync_fail_exec                          = new WordPressCorePackageExecutor(
		static function ( string $action, string $type, string $archive_path ) use ( $sync_fail_upgrader, $admit_source ): mixed {
			unset( $action, $type );
			$extra = array( 'plugin' => 'demo/demo.php' );
			$pre   = RAN_WP_Branch_Updater_WordPressState::$filters['upgrader_pre_download'] ?? null;
			if ( is_callable( $pre ) ) {
				$pre( false, $archive_path, $sync_fail_upgrader, $extra );
			}
			$admit_source( $sync_fail_upgrader, $extra );
			RAN_WP_Branch_Updater_WordPressState::$actions['shutdown'][10][] = array( $sync_fail_upgrader, 'restore_temp_backup' );
			$sync_fail_upgrader->seed_temp_backups(
				array(
					array(
						'slug' => 'demo',
						'src'  => WP_PLUGIN_DIR,
						'dir'  => 'plugins',
					),
				)
			);
			return new WP_Error( 'copy_failed', 'simulated bulk_upgrade failure after clearing .maintenance' );
		}
	);
	if ( is_file( ABSPATH . '.maintenance' ) ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Ensure .maintenance starts absent as after bulk_upgrade().
		unlink( ABSPATH . '.maintenance' );
	}
	$sync_fail_res = $sync_fail_exec->update_plugin( $harden_art, 'demo', 'demo', 'demo/demo.php' );
	$assert(
		FailureReason::CORE_WORDPRESS_UNCERTAIN === $sync_fail_res->get_failure()
			&& 'temp_backup_restore_failed' === $sync_fail_res->get_detail()
			&& 1 === $sync_fail_upgrader->maintenance_enables
			&& is_file( ABSPATH . '.maintenance' ),
		'failed synchronous restore re-enables .maintenance and returns temp_backup_restore_failed'
	);
	// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Clean re-created .maintenance fixture.
	unlink( ABSPATH . '.maintenance' );

	// Runner-level failed synchronous restore proof: BranchDeploymentRunner::run() must return RESTORATION_UNCERTAIN with CORE_WORDPRESS_UNCERTAIN / temp_backup_restore_failed (not MAINTENANCE_REMAINING) even though .maintenance was re-enabled.
	$sync_fail_runner_db          = new RAN_WP_Branch_Updater_WordPressDatabase();
	$sync_fail_runner_db->inserts = array( 1 );
	$sync_fail_runner_db->deletes = array( 1 );
	// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Standalone CLI fixture models WordPress $wpdb global.
	$GLOBALS['wpdb']                                = $sync_fail_runner_db;
	$sync_fail_runner_lock                          = new WordPressUpdaterLock();
	$sync_fail_runner_upgrader                      = new RAN_WP_Branch_Updater_FatalUpgrader();
	$sync_fail_runner_upgrader->restore_should_fail = true;
	$sync_fail_runner_target                        = new BranchTarget( 'plugin', 'demo', 'update', 'demo', 'demo/demo.php' );
	$sync_fail_runner_zip                           = $make_zip( $plugin_zip );
	$sync_fail_runner_exec                          = new WordPressCorePackageExecutor(
		static function ( string $action, string $type, string $archive_path ) use ( $sync_fail_runner_upgrader, $admit_source ): mixed {
			unset( $action, $type );
			$extra = array( 'plugin' => 'demo/demo.php' );
			$pre   = RAN_WP_Branch_Updater_WordPressState::$filters['upgrader_pre_download'] ?? null;
			if ( is_callable( $pre ) ) {
				$pre( false, $archive_path, $sync_fail_runner_upgrader, $extra );
			}
			$admit_source( $sync_fail_runner_upgrader, $extra );
			RAN_WP_Branch_Updater_WordPressState::$actions['shutdown'][10][] = array( $sync_fail_runner_upgrader, 'restore_temp_backup' );
			$sync_fail_runner_upgrader->seed_temp_backups(
				array(
					array(
						'slug' => 'demo',
						'src'  => WP_PLUGIN_DIR,
						'dir'  => 'plugins',
					),
				)
			);
			return new WP_Error( 'copy_failed', 'simulated bulk_upgrade failure after clearing .maintenance' );
		}
	);
	$sync_fail_runner_host                          = new class( $sync_fail_runner_zip, $sync_fail_runner_target, $root, $sync_fail_runner_lock ) implements BranchHost {
		public Outcome|string|null $outcome = null;
		public ?FailureReason $reason       = null;
		public ?string $detail              = null;
		public function __construct(
			private string $zip,
			private BranchTarget $target,
			private string $root,
			private WordPressUpdaterLock $lock
		) {}
		public function acquire_archive(): PreparedArchive {
			$provider = new GitHubFixtureProvider( $this->zip, 'abc123' );
			return PreparedArchive::download_and_validate( $provider->resolved_ref(), $provider->acquire(), $this->target, $this->root . '/custody' );
		}
		public function verify_current_head(): void {}
		public function read_target( string $phase ): array {
			unset( $phase );
			return array(
				'identifier' => 'demo/demo.php',
				'version'    => '1.0.0',
				'active'     => true,
			);
		}
		public function assert_mutation_allowed(): void {}
		public function adopt_managed( string $identifier ): bool {
			unset( $identifier );
			return true;
		}
		public function with_lock( callable $operation ): mixed {
			return $this->lock->run( $operation );
		}
		public function record_resolved_ref( string $ref ): void {
			unset( $ref );
		}
		public function mark_mutation_started(): void {}
		public function finish( Outcome|string $outcome, ?FailureReason $reason = null, ?string $detail = null, bool $cleanup_failed = false ): void {
			unset( $cleanup_failed );
			$this->outcome = $outcome;
			$this->reason  = $reason;
			$this->detail  = $detail;
		}
	};
	$sync_fail_runner                               = new BranchDeploymentRunner(
		$sync_fail_runner_exec,
		ABSPATH . '.maintenance',
		static fn (): string => WP_PLUGIN_DIR . '/demo'
	);
	$sync_fail_runner_out                           = $sync_fail_runner->run( $sync_fail_runner_target, $sync_fail_runner_host );
	$assert(
		Outcome::RESTORATION_UNCERTAIN === $sync_fail_runner_out
			&& Outcome::RESTORATION_UNCERTAIN === $sync_fail_runner_host->outcome
			&& FailureReason::CORE_WORDPRESS_UNCERTAIN === $sync_fail_runner_host->reason
			&& 'temp_backup_restore_failed' === $sync_fail_runner_host->detail
			&& is_file( ABSPATH . '.maintenance' )
			&& 0 === $sync_fail_runner_db->delete_query_count(),
		'runner reports RESTORATION_UNCERTAIN with CORE_WORDPRESS_UNCERTAIN/temp_backup_restore_failed, re-enables .maintenance, and retains auto_updater.lock when synchronous restore fails'
	);
	// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Clean re-created .maintenance fixture.
	unlink( ABSPATH . '.maintenance' );

	// Runner-level post-move throw with failed restore proof: catch(Throwable) must also surface temp_backup_restore_failed -> RESTORATION_UNCERTAIN (not MAINTENANCE_REMAINING).
	$throw_fail_db          = new RAN_WP_Branch_Updater_WordPressDatabase();
	$throw_fail_db->inserts = array( 1 );
	$throw_fail_db->deletes = array( 1 );
	// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Standalone CLI fixture models WordPress $wpdb global.
	$GLOBALS['wpdb']                          = $throw_fail_db;
	$throw_fail_lock                          = new WordPressUpdaterLock();
	$throw_fail_upgrader                      = new RAN_WP_Branch_Updater_FatalUpgrader();
	$throw_fail_upgrader->restore_should_fail = true;
	$throw_fail_exec                          = new WordPressCorePackageExecutor(
		static function ( string $action, string $type, string $archive_path ) use ( $throw_fail_upgrader, $admit_source ): mixed {
			unset( $action, $type );
			$extra = array( 'plugin' => 'demo/demo.php' );
			$pre   = RAN_WP_Branch_Updater_WordPressState::$filters['upgrader_pre_download'] ?? null;
			if ( is_callable( $pre ) ) {
				$pre( false, $archive_path, $throw_fail_upgrader, $extra );
			}
			$admit_source( $throw_fail_upgrader, $extra );
			$throw_fail_upgrader->seed_temp_backups(
				array(
					array(
						'slug' => 'demo',
						'src'  => WP_PLUGIN_DIR,
						'dir'  => 'plugins',
					),
				)
			);
			throw new RuntimeException( 'simulated plugin throw after temp backup move' );
		}
	);
	$throw_fail_host                          = new class( $sync_fail_runner_zip, $sync_fail_runner_target, $root, $throw_fail_lock ) implements BranchHost {
		public Outcome|string|null $outcome = null;
		public ?FailureReason $reason       = null;
		public ?string $detail              = null;
		public function __construct(
			private string $zip,
			private BranchTarget $target,
			private string $root,
			private WordPressUpdaterLock $lock
		) {}
		public function acquire_archive(): PreparedArchive {
			$provider = new GitHubFixtureProvider( $this->zip, 'abc123' );
			return PreparedArchive::download_and_validate( $provider->resolved_ref(), $provider->acquire(), $this->target, $this->root . '/custody' );
		}
		public function verify_current_head(): void {}
		public function read_target( string $phase ): array {
			unset( $phase );
			return array(
				'identifier' => 'demo/demo.php',
				'version'    => '1.0.0',
				'active'     => true,
			);
		}
		public function assert_mutation_allowed(): void {}
		public function adopt_managed( string $identifier ): bool {
			unset( $identifier );
			return true;
		}
		public function with_lock( callable $operation ): mixed {
			return $this->lock->run( $operation );
		}
		public function record_resolved_ref( string $ref ): void {
			unset( $ref );
		}
		public function mark_mutation_started(): void {}
		public function finish( Outcome|string $outcome, ?FailureReason $reason = null, ?string $detail = null, bool $cleanup_failed = false ): void {
			unset( $cleanup_failed );
			$this->outcome = $outcome;
			$this->reason  = $reason;
			$this->detail  = $detail;
		}
	};
	$throw_fail_runner                        = new BranchDeploymentRunner(
		$throw_fail_exec,
		ABSPATH . '.maintenance',
		static fn (): string => WP_PLUGIN_DIR . '/demo'
	);
	$throw_fail_out                           = $throw_fail_runner->run( $sync_fail_runner_target, $throw_fail_host );
	$assert(
		Outcome::RESTORATION_UNCERTAIN === $throw_fail_out
			&& Outcome::RESTORATION_UNCERTAIN === $throw_fail_host->outcome
			&& FailureReason::CORE_WORDPRESS_UNCERTAIN === $throw_fail_host->reason
			&& 'temp_backup_restore_failed' === $throw_fail_host->detail
			&& is_file( ABSPATH . '.maintenance' )
			&& 0 === $throw_fail_db->delete_query_count(),
		'runner reports RESTORATION_UNCERTAIN with CORE_WORDPRESS_UNCERTAIN/temp_backup_restore_failed, re-enables .maintenance, and retains auto_updater.lock when a post-move throw fails to restore'
	);
	// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Clean re-created .maintenance fixture.
	unlink( ABSPATH . '.maintenance' );

	// Symlinked live target directory fails restored_directory_exists() as temp_backup_restore_failed (is_dir() && ! is_link()), while a real directory passes.
	$symlink_real_target = $root . '/real-plugin-dir';
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create real plugin directory target for symlink restore proof.
	mkdir( $symlink_real_target, 0700, true );
	$symlink_live_dir = WP_PLUGIN_DIR . '/demo-link';
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create live dir for real-directory control and symlink restore proof.
	mkdir( $symlink_live_dir, 0700, true );
	$symlink_backup = array(
		array(
			'slug' => 'demo-link',
			'src'  => WP_PLUGIN_DIR,
			'dir'  => 'plugins',
		),
	);
	$real_upgrader  = new RAN_WP_Branch_Updater_FatalUpgrader();
	$real_exec      = new WordPressCorePackageExecutor(
		static function ( string $action, string $type, string $archive_path ) use ( $real_upgrader, $admit_source, $symlink_backup ): mixed {
			unset( $action, $type );
			$extra = array( 'plugin' => 'demo-link/demo.php' );
			$pre   = RAN_WP_Branch_Updater_WordPressState::$filters['upgrader_pre_download'] ?? null;
			if ( is_callable( $pre ) ) {
				$pre( false, $archive_path, $real_upgrader, $extra );
			}
			$admit_source( $real_upgrader, $extra );
			RAN_WP_Branch_Updater_WordPressState::$actions['shutdown'][10][] = array( $real_upgrader, 'restore_temp_backup' );
			$real_upgrader->seed_temp_backups( $symlink_backup );
			$real_upgrader->seed_temp_restores( $symlink_backup );
			return new WP_Error( 'copy_failed', 'simulated restore keeping real live directory' );
		}
	);
	$real_res       = $real_exec->update_plugin( $harden_art, 'demo-link', 'demo', 'demo-link/demo.php' );
	$assert(
		1 === $real_upgrader->restore_calls
			&& FailureReason::CORE_WORDPRESS_FAILED === $real_res->get_failure()
			&& 'copy_failed' === $real_res->get_detail(),
		'real restored live target directory does not fail as temp_backup_restore_failed'
	);
	$symlink_upgrader = new RAN_WP_Branch_Updater_FatalUpgrader();
	$symlink_exec     = new WordPressCorePackageExecutor(
		static function ( string $action, string $type, string $archive_path ) use ( $symlink_upgrader, $admit_source, $symlink_live_dir, $symlink_real_target, $symlink_backup ): mixed {
			unset( $action, $type );
			$extra = array( 'plugin' => 'demo-link/demo.php' );
			$pre   = RAN_WP_Branch_Updater_WordPressState::$filters['upgrader_pre_download'] ?? null;
			if ( is_callable( $pre ) ) {
				$pre( false, $archive_path, $symlink_upgrader, $extra );
			}
			$admit_source( $symlink_upgrader, $extra );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Replace live target dir with symlink before restore completes.
			rmdir( $symlink_live_dir );
			symlink( $symlink_real_target, $symlink_live_dir );
			RAN_WP_Branch_Updater_WordPressState::$actions['shutdown'][10][] = array( $symlink_upgrader, 'restore_temp_backup' );
			$symlink_upgrader->seed_temp_backups( $symlink_backup );
			$symlink_upgrader->seed_temp_restores( $symlink_backup );
			return new WP_Error( 'copy_failed', 'simulated restore leaving symlink at live target' );
		}
	);
	$symlink_res      = $symlink_exec->update_plugin( $harden_art, 'demo-link', 'demo', 'demo-link/demo.php' );
	$assert(
		1 === $symlink_upgrader->restore_calls
			&& FailureReason::CORE_WORDPRESS_UNCERTAIN === $symlink_res->get_failure()
			&& 'temp_backup_restore_failed' === $symlink_res->get_detail(),
		'symlinked restored live target directory fails closed as temp_backup_restore_failed even when restore_temp_backup() returns true'
	);
	// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove symlink fixture and maintenance marker.
	unlink( $symlink_live_dir );
	if ( is_file( ABSPATH . '.maintenance' ) ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Clean re-created .maintenance fixture.
		unlink( ABSPATH . '.maintenance' );
	}

	// Additional WordPress Core ZipArchive and copy_dir error codes pass through UPGRADER_ERROR_CODES.
	foreach ( array( 'copy_failed_copy_dir', 'stat_failed_ziparchive', 'extract_failed_ziparchive', 'empty_archive_ziparchive' ) as $extra_code ) {
		$code_exec = new WordPressCorePackageExecutor( static fn (): WP_Error => new WP_Error( $extra_code, 'raw path /secret' ) );
		$code_res  = $code_exec->install_plugin( $harden_art, 'demo', 'demo' );
		$assert(
			FailureReason::CORE_WORDPRESS_FAILED === $code_res->get_failure() && $extra_code === $code_res->get_detail(),
			'UPGRADER_ERROR_CODES retains Core error code: ' . $extra_code
		);
	}

	// Multisite theme update enables $upgrader->maintenance_mode(true) right before directory swap and clears it in finalize_temp_backup(); single-site leaves it off.
	$ms_theme_zip_path = $root . '/ms-theme.zip';
	$ms_theme_zip      = new ZipArchive();
	$ms_theme_zip->open( $ms_theme_zip_path, ZipArchive::CREATE | ZipArchive::OVERWRITE );
	$ms_theme_zip->addFromString( 'repo/demo/style.css', "/*\nTheme Name: Demo Theme\nVersion: 2.0.0\n*/\n" );
	$ms_theme_zip->addFromString( 'repo/demo/index.php', "<?php\n" );
	$ms_theme_zip->close();
	$ms_theme_target = new BranchTarget( 'theme', 'demo', 'update', 'demo', 'demo' );
	$ms_theme_art    = PreparedArchive::download_and_validate(
		'abc123',
		static function ( string $dest ) use ( $ms_theme_zip_path ): void {
			copy( $ms_theme_zip_path, $dest );
		},
		$ms_theme_target,
		$root . '/ms-theme-stage'
	);
	foreach ( array( false, true ) as $is_ms ) {
		RAN_WP_Branch_Updater_WordPressState::$multisite = $is_ms;
		$ms_upgrader                                     = new RAN_WP_Branch_Updater_FatalUpgrader();
		$saw_maint_in_swap                               = false;
		$ms_exec = new WordPressCorePackageExecutor(
			static function ( string $action, string $type, string $archive_path ) use ( $ms_upgrader, $admit_source, &$saw_maint_in_swap ): mixed {
				$extra = array(
					'type'   => $type,
					'action' => $action,
					'theme'  => 'demo',
				);
				$pre   = RAN_WP_Branch_Updater_WordPressState::$filters['upgrader_pre_download'] ?? null;
				if ( is_callable( $pre ) ) {
					$pre( false, $archive_path, $ms_upgrader, $extra );
				}
				$admit_source( $ms_upgrader, $extra );
				$saw_maint_in_swap = is_file( ABSPATH . '.maintenance' );
				foreach ( RAN_WP_Branch_Updater_WordPressState::$actions['upgrader_process_complete'][100] ?? array() as $cb ) {
					$cb( $ms_upgrader, $extra );
				}
				return true;
			}
		);
		$ms_res  = $ms_exec->update_theme( $ms_theme_art, 'demo', 'demo', 'demo' );
		$assert(
			$ms_res->is_successful()
				&& $saw_maint_in_swap === $is_ms
				&& ( $is_ms ? 1 : 0 ) === $ms_upgrader->maintenance_enables
				&& ( $is_ms ? 1 : 0 ) === $ms_upgrader->maintenance_clears
				&& ! is_file( ABSPATH . '.maintenance' ),
			'theme update maintenance_mode matches multisite=' . ( $is_ms ? 'true' : 'false' )
		);
	}
	RAN_WP_Branch_Updater_WordPressState::$multisite = false;
	$ms_theme_art->cleanup();
	// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Clean temporary Multisite theme fixture ZIP.
	unlink( $ms_theme_zip_path );

	// Subprocess abrupt-termination & real fatal-timeout shutdown proofs:
	// - shutdown:9 runs before Core's shutdown:100 delete_temp_backup, restores temp_backups & clears .maintenance;
	// - shutdown:PHP_INT_MAX-2 unlinks staged archive; shutdown:PHP_INT_MAX releases lock;
	// - failed restore, missing live target with empty temp_backups, and crash mid-finalize all keep .maintenance and retain auto_updater.lock.
	$run_fatal_probe = static function ( string $mode ) use ( $root ): array {
		$report_path = $root . '/fatal-probe-' . $mode . '.txt';
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open -- Fresh child PHP process proves abrupt-termination and engine-timeout shutdown recovery sequence.
		$process = proc_open(
			array( PHP_BINARY, __FILE__, '--fatal-probe=' . $mode, $report_path ),
			array(
				0 => array( 'pipe', 'r' ),
				1 => array( 'pipe', 'w' ),
				2 => array( 'pipe', 'w' ),
			),
			$pipes
		);
		if ( ! is_resource( $process ) ) {
			throw new RuntimeException( 'Cannot start fatal-probe child process.' );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close child stdin pipe.
		fclose( $pipes[0] );
		stream_get_contents( $pipes[1] );
		stream_get_contents( $pipes[2] );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close child stdout pipe.
		fclose( $pipes[1] );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close child stderr pipe.
		fclose( $pipes[2] );
		$exit_code = proc_close( $process );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read local report written by child shutdown handler.
		$raw = is_file( $report_path ) ? file_get_contents( $report_path ) : false;
		if ( is_file( $report_path ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Clean fatal-probe report file.
			unlink( $report_path );
		}
		if ( ! is_string( $raw ) ) {
			throw new RuntimeException( 'Fatal probe did not write report for mode ' . $mode );
		}
		$raw_parts = explode( ',', trim( $raw ) );
		return array(
			'exit_code'            => $exit_code,
			'restore_calls'        => (int) ( $raw_parts[0] ?? -1 ),
			'delete_calls'         => (int) ( $raw_parts[1] ?? -1 ),
			'maintenance_exists'   => '1' === ( $raw_parts[2] ?? '' ),
			'artifact_exists'      => '1' === ( $raw_parts[3] ?? '' ),
			'lock_release_queries' => (int) ( $raw_parts[4] ?? -1 ),
			'events'               => (string) ( $raw_parts[5] ?? '' ),
		);
	};
	$fatal_ok        = $run_fatal_probe( 'ok' );
	$assert(
		0 !== $fatal_ok['exit_code']
			&& 1 === $fatal_ok['restore_calls']
			&& 1 === $fatal_ok['delete_calls']
			&& 'restore>delete' === $fatal_ok['events']
			&& false === $fatal_ok['maintenance_exists']
			&& false === $fatal_ok['artifact_exists']
			&& 1 === $fatal_ok['lock_release_queries'],
		'abrupt termination with confirmed restore runs restore before priority-100 delete, clears maintenance, unlinks archive, and releases lock'
	);
	$fatal_timeout = $run_fatal_probe( 'timeout' );
	$assert(
		0 !== $fatal_timeout['exit_code']
			&& 1 === $fatal_timeout['restore_calls']
			&& 1 === $fatal_timeout['delete_calls']
			&& 'restore>delete' === $fatal_timeout['events']
			&& false === $fatal_timeout['maintenance_exists']
			&& false === $fatal_timeout['artifact_exists']
			&& 1 === $fatal_timeout['lock_release_queries'],
		'real PHP engine max_execution_time fatal restores backup, clears maintenance, unlinks archive, and releases lock'
	);
	$fatal_fail = $run_fatal_probe( 'fail' );
	$assert(
		0 !== $fatal_fail['exit_code']
			&& 1 === $fatal_fail['restore_calls']
			&& 0 === $fatal_fail['delete_calls']
			&& true === $fatal_fail['maintenance_exists']
			&& false === $fatal_fail['artifact_exists']
			&& 0 === $fatal_fail['lock_release_queries'],
		'abrupt termination with failed restore preserves temp backup and maintenance and retains auto_updater.lock'
	);
	$fatal_missing = $run_fatal_probe( 'missing_target' );
	$assert(
		0 !== $fatal_missing['exit_code']
			&& 0 === $fatal_missing['restore_calls']
			&& 0 === $fatal_missing['delete_calls']
			&& true === $fatal_missing['maintenance_exists']
			&& false === $fatal_missing['artifact_exists']
			&& 0 === $fatal_missing['lock_release_queries'],
		'abrupt termination after live target removal before temp_backups[] push fails closed with maintenance and lock retained'
	);
	$fatal_mid_finalize = $run_fatal_probe( 'mid_finalize' );
	$assert(
		0 !== $fatal_mid_finalize['exit_code']
			&& 1 === $fatal_mid_finalize['restore_calls']
			&& 0 === $fatal_mid_finalize['delete_calls']
			&& true === $fatal_mid_finalize['maintenance_exists']
			&& false === $fatal_mid_finalize['artifact_exists']
			&& 0 === $fatal_mid_finalize['lock_release_queries'],
		'abrupt termination mid-finalize_temp_backup does not re-run restore, re-enables maintenance, and retains auto_updater.lock'
	);
	$fatal_mid_delete = $run_fatal_probe( 'mid_delete' );
	$assert(
		0 !== $fatal_mid_delete['exit_code']
			&& 0 === $fatal_mid_delete['restore_calls']
			&& 1 === $fatal_mid_delete['delete_calls']
			&& false === $fatal_mid_delete['maintenance_exists']
			&& false === $fatal_mid_delete['artifact_exists']
			&& 1 === $fatal_mid_delete['lock_release_queries'],
		'abrupt termination during best-effort delete_temp_backup after healthy update does not enable maintenance and still releases auto_updater.lock'
	);

	// Non-removable output buffer, install translation deferral, check_package/theme-cache hook cleanup, no-op up_to_date / unadmitted source refusal, foreign completion filtering, and defensive skin property declaration across plugin/theme install and update.
	foreach ( array(
		'plugin:update'                  => 'deployed,1,0,1,0,0,0,-1,-,-',
		'plugin:update:noop'             => 'upgrader_failed,1,0,1,0,0,0,-1,core_wordpress_failed,up_to_date',
		'plugin:update:foreign_complete' => 'deployed,1,0,1,0,0,0,-1,-,-',
		'plugin:update:foreign_match'    => 'restoration_uncertain,1,0,1,0,0,0,-1,core_operation_mismatch,-',
		'plugin:update:self_mismatch'    => 'restoration_uncertain,1,0,1,0,0,0,-1,core_operation_mismatch,-',
		'theme:update'                   => 'deployed,1,0,1,0,0,0,-1,-,-',
		'theme:update:noop'              => 'upgrader_failed,1,0,1,0,0,0,-1,core_wordpress_refused,-',
		'plugin:install'                 => 'deployed,1,0,1,0,0,0,-1,-,-',
		'theme:install'                  => 'deployed,1,0,1,0,0,1,2,-,-',
	) as $ob_spec => $ob_expected ) {
		$ob_report = $root . '/ob-probe-' . str_replace( ':', '-', $ob_spec ) . '.txt';
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open -- Fresh child PHP process isolates real run_core_operation() hooks, skin properties, and non-removable output buffer.
		$ob_proc = proc_open(
			array( PHP_BINARY, __FILE__, '--ob-probe=' . $ob_spec, $ob_report ),
			array(
				0 => array( 'pipe', 'r' ),
				1 => array( 'pipe', 'w' ),
				2 => array( 'pipe', 'w' ),
			),
			$ob_pipes
		);
		$assert( is_resource( $ob_proc ), 'can start non-removable OB/install/skin probe for ' . $ob_spec );
		if ( is_resource( $ob_proc ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close child stdin pipe.
			fclose( $ob_pipes[0] );
			stream_get_contents( $ob_pipes[1] );
			stream_get_contents( $ob_pipes[2] );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close child stdout pipe.
			fclose( $ob_pipes[1] );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close child stderr pipe.
			fclose( $ob_pipes[2] );
			$ob_exit = proc_close( $ob_proc );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read local report written by child OB probe.
			$ob_raw = is_file( $ob_report ) ? file_get_contents( $ob_report ) : false;
			if ( is_file( $ob_report ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove child OB probe report.
				unlink( $ob_report );
			}
			$assert(
				0 === $ob_exit && trim( (string) $ob_raw ) === $ob_expected,
				'child probe for ' . $ob_spec . ' terminates cleanly with zero notices/deprecations and expected hook cleanup (got exit=' . $ob_exit . ', report=' . trim( (string) $ob_raw ) . ', expected=' . $ob_expected . ')'
			);
		}
	}

	// Install attaches async_update_translation=false at PHP_INT_MAX and detaches it in finally; malformed/short-arg hook callbacks do not TypeError/ArgumentCountError; genuine + malformed completion still fails closed; post-priority-10 source mutations fail closed with source_invalid.
	[, $install_hook_art] = $prepared( 'plugin', $plugin_zip, 'install' );
	try {
		$seen_async = null;
		$hooks_exec = new WordPressCorePackageExecutor(
			static function ( string $action, string $type, string $archive_path ) use ( &$seen_async, $assert ): mixed {
				unset( $action, $type, $archive_path );
				$tr         = RAN_WP_Branch_Updater_WordPressState::$filters_by_priority['async_update_translation'][ PHP_INT_MAX ][0] ?? null;
				$seen_async = is_callable( $tr ) ? $tr() : null;
				// Short-arg and malformed-arg hook invocations must not throw TypeError or ArgumentCountError.
				foreach ( array( 'upgrader_pre_download', 'pre_unzip_file', 'upgrader_install_package_result' ) as $hook_name ) {
					$cb = RAN_WP_Branch_Updater_WordPressState::$filters[ $hook_name ] ?? null;
					$assert( is_callable( $cb ), $hook_name . ' filter is registered' );
					if ( is_callable( $cb ) ) {
						$cb();
						$cb( false, 'not-matching', new stdClass(), 'not-an-array' );
					}
				}
				foreach ( RAN_WP_Branch_Updater_WordPressState::$filters_by_priority['upgrader_source_selection'] ?? array() as $callbacks ) {
					foreach ( $callbacks as $cb ) {
						$cb();
						$cb( '/tmp/irrelevant', '/tmp', new stdClass(), 'not-an-array' );
					}
				}
				// Send one genuine completion followed by a malformed non-array completion so fail-closed recording is proven.
				foreach ( RAN_WP_Branch_Updater_WordPressState::$actions['upgrader_process_complete'][100] ?? array() as $cb ) {
					$cb(
						new RAN_WP_Branch_Updater_FatalUpgrader(),
						array(
							'type'   => 'plugin',
							'action' => 'install',
						)
					);
					$cb( 'not-an-object', 'not-an-array' );
				}
				return true;
			}
		);
		$hooks_res  = $hooks_exec->install_plugin( $install_hook_art, 'demo', 'demo' );
		$assert( false === $seen_async, 'async_update_translation returns false at PHP_INT_MAX during plugin install' );
		$assert( array() === ( RAN_WP_Branch_Updater_WordPressState::$filters_by_priority['async_update_translation'] ?? array() ), 'async_update_translation filter is detached after install' );
		$assert( FailureReason::CORE_OPERATION_MISMATCH === $hooks_res->get_failure(), 'genuine plus malformed completion payload fails closed with CORE_OPERATION_MISMATCH' );

		// Post-priority-10 upgrader_source_selection mutations (alternate path or non-string) must be refused by source_observer at PHP_INT_MAX with source_invalid.
		foreach ( array(
			'path swap'  => static fn (): string => '/tmp/attacker-injected/',
			'non-string' => static fn (): int => 123,
		) as $mutation_label => $hijack_hook ) {
			$mutated_source_exec = new WordPressCorePackageExecutor(
				static function ( string $action, string $type ) use ( $admit_source, $assert, $hijack_hook, $mutation_label ): mixed {
					$extra = array(
						'type'   => $type,
						'action' => $action,
					);
					add_filter( 'upgrader_source_selection', $hijack_hook, 20, 1 );
					try {
						$result = $admit_source( new RAN_WP_Branch_Updater_FatalUpgrader(), $extra );
						$assert( $result instanceof WP_Error && 'ran_branch_deployment_invalid_package_source' === $result->get_error_code() && 'source_invalid' === $result->get_error_data(), 'priority-20 ' . $mutation_label . ' is refused with source_invalid' );
						return $result;
					} finally {
						remove_filter( 'upgrader_source_selection', $hijack_hook, 20 );
					}
				}
			);
			$mutated_source_res  = $mutated_source_exec->install_plugin( $install_hook_art, 'demo', 'demo' );
			$assert( FailureReason::CORE_WORDPRESS_FAILED === $mutated_source_res->get_failure() && 'source_invalid' === $mutated_source_res->get_detail(), 'executor surfaces post-priority-10 ' . $mutation_label . ' as CORE_WORDPRESS_FAILED/source_invalid' );
		}

		// Admitted source is recorded when extracted folder already matches slug, and resets on a later failed matching call so stale admission cannot be replayed.
		$reset_source_exec = new WordPressCorePackageExecutor(
			static function ( string $action, string $type ) use ( $root, $assert ): mixed {
				$extra    = array(
					'type'   => $type,
					'action' => $action,
				);
				$remote   = $root . '/slug-match-' . bin2hex( random_bytes( 4 ) );
				$slug_dir = $remote . '/demo';
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create slug-named extracted folder for same-path admission proof.
				$assert( mkdir( $slug_dir, 0700, true ), 'create slug-named source dir' );
				$prev_fs = $GLOBALS['wp_filesystem'] ?? null;
				// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Temporary direct-filesystem stub for source_selection_filter() proof.
				$GLOBALS['wp_filesystem'] = new RAN_WP_Branch_Updater_DirectFilesystem();
				try {
					$admitted = RAN_WP_Branch_Updater_WordPressState::apply_registered_filters( 'upgrader_source_selection', $slug_dir, $remote, new RAN_WP_Branch_Updater_FatalUpgrader(), $extra );
					$assert( is_string( $admitted ) && trailingslashit( (string) realpath( $slug_dir ) ) === $admitted, 'slug-named source folder passes priority-10 and PHP_INT_MAX admission' );
					$p10      = RAN_WP_Branch_Updater_WordPressState::$filters_by_priority['upgrader_source_selection'][10][0] ?? null;
					$observer = RAN_WP_Branch_Updater_WordPressState::$filters_by_priority['upgrader_source_selection'][ PHP_INT_MAX ][0] ?? null;
					$assert( is_callable( $p10 ) && is_callable( $observer ), 'priority-10 and PHP_INT_MAX filters are registered' );
					if ( is_callable( $p10 ) && is_callable( $observer ) ) {
						$p10( null, $remote, new RAN_WP_Branch_Updater_FatalUpgrader(), $extra );
						$replayed = $observer( $admitted, $remote, new RAN_WP_Branch_Updater_FatalUpgrader(), $extra );
						$assert( $replayed instanceof WP_Error && 'source_invalid' === $replayed->get_error_data(), 'failed matching call resets admitted_source so replay fails with source_invalid' );
						return $replayed;
					}
					return null;
				} finally {
					// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore standalone fixture $wp_filesystem global.
					$GLOBALS['wp_filesystem'] = $prev_fs;
				}
			}
		);
		$reset_source_res  = $reset_source_exec->install_plugin( $install_hook_art, 'demo', null );
		$assert( FailureReason::CORE_WORDPRESS_FAILED === $reset_source_res->get_failure() && 'source_invalid' === $reset_source_res->get_detail(), 'executor surfaces replayed source after failed admission as source_invalid' );

		// transient_filter() accepts 0 arguments safely without ArgumentCountError.
		$tf_method = new ReflectionMethod( WordPressCorePackageExecutor::class, 'transient_filter' );
		$tf_cb     = $tf_method->invoke( $hooks_exec, 'plugin', (object) array( 'new_version' => '1.2.3' ), 'demo/demo.php' );
		$assert( is_callable( $tf_cb ) && is_object( $tf_cb() ), 'transient_filter() accepts 0 arguments cleanly' );

		// Skipping priority-10 source_selection_filter (leaving $admitted_source null) must also be refused by source_observer at PHP_INT_MAX.
		$bypass_source_exec = new WordPressCorePackageExecutor(
			static function ( string $action, string $type ) use ( $assert ): mixed {
				$observer = RAN_WP_Branch_Updater_WordPressState::$filters_by_priority['upgrader_source_selection'][ PHP_INT_MAX ][0] ?? null;
				$assert( is_callable( $observer ), 'source_observer is registered at PHP_INT_MAX' );
				$result = is_callable( $observer ) ? $observer(
					'/tmp/unadmitted/',
					'/tmp',
					new RAN_WP_Branch_Updater_FatalUpgrader(),
					array(
						'type'   => $type,
						'action' => $action,
					)
				) : null;
				$assert( $result instanceof WP_Error && 'ran_branch_deployment_invalid_package_source' === $result->get_error_code() && 'source_invalid' === $result->get_error_data(), 'unadmitted source is refused at PHP_INT_MAX with source_invalid' );
				return $result;
			}
		);
		$bypass_source_res  = $bypass_source_exec->install_plugin( $install_hook_art, 'demo', 'demo' );
		$assert( FailureReason::CORE_WORDPRESS_FAILED === $bypass_source_res->get_failure() && 'source_invalid' === $bypass_source_res->get_detail(), 'executor surfaces unadmitted source bypass as CORE_WORDPRESS_FAILED/source_invalid' );
	} finally {
		$install_hook_art->cleanup();
	}

	// Tamper in place between upgrader_pre_download and pre_unzip_file -> caught at pre_unzip_file as archive_changed_digest.
	$uz_tamper_exec = new WordPressCorePackageExecutor(
		static function ( string $action, string $type, string $archive_path ) use ( $harden_path ): mixed {
			$pre = RAN_WP_Branch_Updater_WordPressState::$filters['upgrader_pre_download'] ?? null;
			if ( is_callable( $pre ) ) {
				$pre(
					false,
					$archive_path,
					null,
					array(
						'type'   => $type,
						'action' => $action,
						'plugin' => 'demo/demo.php',
					)
				);
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Tamper archive bytes in place between download and unzip.
			file_put_contents( $harden_path, str_repeat( 'z', (int) filesize( $harden_path ) ) );
			$uz = RAN_WP_Branch_Updater_WordPressState::$filters['pre_unzip_file'] ?? null;
			return is_callable( $uz ) ? $uz( null, $archive_path ) : null;
		}
	);
	$uz_tamper_res  = $uz_tamper_exec->update_plugin( $harden_art, 'demo', 'demo', 'demo/demo.php' );
	$assert( FailureReason::CORE_INVALID_REQUEST === $uz_tamper_res->get_failure() && 'archive_changed_digest' === $uz_tamper_res->get_detail(), 'in-place tamper between pre_download and pre_unzip_file is caught as archive_changed_digest' );

	// Inconsistent two-view ZIP (local vs central filename mismatch) is refused at pre_unzip_file before WordPress can fall back to PclZip, and non-PreparedArchive header lookup refuses a theme ZIP whose central name is style.css.
	$make_polyglot_zip      = static function ( string $local_name, string $central_name, string $payload ): string {
		$crc  = crc32( $payload );
		$len  = strlen( $payload );
		$lfh  = pack( 'VvvvvvVVVvv', 0x04034b50, 20, 0, 0, 0, 0, $crc, $len, $len, strlen( $local_name ), 0 ) . $local_name . $payload;
		$cdh  = pack( 'VvvvvvvVVVvvvvvVV', 0x02014b50, 0x0314, 20, 0, 0, 0, 0, $crc, $len, $len, strlen( $central_name ), 0, 0, 0, 0, 0100644 << 16, 0 ) . $central_name;
		$eocd = pack( 'VvvvvVVv', 0x06054b50, 0, 0, 1, 1, strlen( $cdh ), strlen( $lfh ), 0 );
		return $lfh . $cdh . $eocd;
	};
	$polyglot_path          = $root . '/polyglot-pre-unzip.zip';
	$polyglot_theme_path    = $root . '/polyglot-theme-header.zip';
	$polyglot_theme_payload = "/*\nTheme Name: Demo\nVersion: 1.2.3\n*/\n";
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write isolated synthetic polyglot ZIP fixtures for pre_unzip_file and archive_header refusal proofs.
	file_put_contents( $polyglot_path, $make_polyglot_zip( 'repository/demo/CON.php', 'repository/demo/ok1.php', "<?php\n/* Plugin Name: Demo\n * Version: 1.2.3 */\n" ) );
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write isolated synthetic theme polyglot ZIP fixture with valid central style.css entry.
	file_put_contents( $polyglot_theme_path, $make_polyglot_zip( 'repository/demo/CON.1.css', 'repository/demo/style.css', $polyglot_theme_payload ) );
	try {
		$polyglot_art  = $raw_artifact( $polyglot_path );
		$polyglot_exec = new WordPressCorePackageExecutor(
			static function ( string $action, string $type, string $archive_path ): mixed {
				unset( $action, $type );
				$uz = RAN_WP_Branch_Updater_WordPressState::$filters['pre_unzip_file'] ?? null;
				return is_callable( $uz ) ? $uz( null, $archive_path ) : null;
			}
		);
		$polyglot_res  = $polyglot_exec->update_plugin( $polyglot_art, 'demo', 'demo', 'demo/demo.php' );
		$assert( FailureReason::CORE_INVALID_REQUEST === $polyglot_res->get_failure() && 'archive_inconsistent' === $polyglot_res->get_detail(), 'inconsistent ZIP is refused at pre_unzip_file with archive_inconsistent' );
		// Verify the theme polyglot opens without CHECKCONS and exposes style.css, then confirm archive_header() refuses it under CHECKCONS.
		$theme_probe = new ZipArchive();
		$assert( true === $theme_probe->open( $polyglot_theme_path, ZipArchive::RDONLY ), 'theme polyglot fixture opens without CHECKCONS' );
		$assert( 'repository/demo/style.css' === $theme_probe->getNameIndex( 0, ZipArchive::FL_UNCHANGED ), 'theme polyglot central directory exposes style.css' );
		$theme_probe->close();
		$polyglot_theme_art = $raw_artifact( $polyglot_theme_path );
		$polyglot_theme_res = $polyglot_exec->install_theme( $polyglot_theme_art, 'demo', 'demo' );
		$assert( FailureReason::CORE_INVALID_REQUEST === $polyglot_theme_res->get_failure() && 'theme_archive_invalid' === $polyglot_theme_res->get_detail(), 'non-PreparedArchive header lookup refuses inconsistent theme ZIP with theme_archive_invalid' );
	} finally {
		foreach ( array( $polyglot_path, $polyglot_theme_path ) as $poly_file ) {
			if ( is_file( $poly_file ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Clean synthetic polyglot ZIP fixture.
				unlink( $poly_file );
			}
		}
	}

	// Core Plugin_Upgrader::upgrade() drops WP_Error to null/true; observed upgrader_install_package_result error must still surface as CORE_WORDPRESS_FAILED.
	foreach ( array(
		'null return after incompatible_archive' => array( null, 'incompatible_archive' ),
		'true return after filtered copy_failed' => array( true, 'copy_failed' ),
	) as $case_label => [$core_return, $error_code] ) {
		[, $obs_art] = $prepared( 'plugin', $plugin_zip, 'update' );
		try {
			$obs_exec = new WordPressCorePackageExecutor(
				static function ( string $action, string $type ) use ( $core_return, $error_code ): mixed {
					$extra   = array(
						'type'   => $type,
						'action' => $action,
						'plugin' => 'demo/demo.php',
					);
					$observe = RAN_WP_Branch_Updater_WordPressState::$filters['upgrader_install_package_result'] ?? null;
					if ( is_callable( $observe ) ) {
						$observe( new WP_Error( $error_code, 'controlled failure' ), $extra );
					}
					return $core_return;
				}
			);
			$obs_res  = $obs_exec->update_plugin( $obs_art, 'demo', 'demo', 'demo/demo.php' );
			$assert( FailureReason::CORE_WORDPRESS_FAILED === $obs_res->get_failure() && $error_code === $obs_res->get_detail(), 'observed install_package error surfaces (' . $case_label . ')' );
		} finally {
			$obs_art->cleanup();
		}
	}
} finally {
	if ( is_file( $harden_path ) ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Clean tampered hardening fixture archive.
		unlink( $harden_path );
	}
}

// 6. Direct filesystem enforcement: non-direct get_filesystem_method(), non-direct $wp_filesystem, and FS_METHOD !== 'direct' all fail closed with FILESYSTEM_UNSUPPORTED.
[$fs_target, $fs_art] = $prepared( 'plugin', $plugin_zip );
try {
	$assert( WordPressCorePackageExecutor::is_direct_filesystem_available( true ), 'direct filesystem method passes when get_filesystem_method() returns direct' );

	// Non-direct get_filesystem_method() -> preflight() throws PREFLIGHT_FAILED(FILESYSTEM_UNSUPPORTED) and execute_operation() returns FILESYSTEM_UNSUPPORTED before hooks.
	RAN_WP_Branch_Updater_WordPressState::$fs_method = 'ssh2';
	$assert( ! WordPressCorePackageExecutor::is_direct_filesystem_available( true ), 'ssh2 filesystem method is refused' );
	$fs_preflight_err = null;
	try {
		$core->preflight( $fs_target, $fs_art );
	} catch ( BranchFailure $err ) {
		$fs_preflight_err = $err;
	}
	$assert( $fs_preflight_err instanceof BranchFailure && Outcome::PREFLIGHT_FAILED === $fs_preflight_err->outcome && FailureReason::FILESYSTEM_UNSUPPORTED === $fs_preflight_err->reason, 'preflight() refuses non-direct get_filesystem_method() with PREFLIGHT_FAILED/FILESYSTEM_UNSUPPORTED' );
	$before_fs     = RAN_WP_Branch_Updater_WordPressState::$hook_calls;
	$fs_exec_error = $core->install_plugin( $fs_art, 'demo', 'demo' );
	$assert( FailureReason::FILESYSTEM_UNSUPPORTED === $fs_exec_error->get_failure() && RAN_WP_Branch_Updater_WordPressState::$hook_calls === $before_fs, 'execute_operation() refuses non-direct filesystem before registering hooks' );
	RAN_WP_Branch_Updater_WordPressState::$fs_method = 'direct';

	// Non-WP_Filesystem_Direct global -> fails is_direct_filesystem_available() and source_selection_filter().
	// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Standalone CLI fixture models WordPress $wp_filesystem global.
	$GLOBALS['wp_filesystem'] = new stdClass();
	$assert( ! WordPressCorePackageExecutor::is_direct_filesystem_available( true ), 'non-WP_Filesystem_Direct $wp_filesystem is refused' );
	$source_filter_ref = new ReflectionMethod( $core, 'source_selection_filter' );
	$source_filter_cb  = $source_filter_ref->invoke( $core, 'demo', null, 'plugin', 'install', null );
	$source_res        = $source_filter_cb(
		$root . '/src',
		$root,
		new stdClass(),
		array(
			'type'   => 'plugin',
			'action' => 'install',
		)
	);
	$assert( $source_res instanceof WP_Error && 'ran_branch_deployment_invalid_package_source' === $source_res->get_error_code() && 'filesystem_unsupported' === $source_res->get_error_data(), 'source_selection_filter() refuses non-WP_Filesystem_Direct with filesystem_unsupported' );
	// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Clear standalone fixture $wp_filesystem global.
	$GLOBALS['wp_filesystem'] = null;

	// A filesystem_method callback replacing $wp_filesystem with a non-direct instance during get_filesystem_method() must still fail closed.
	RAN_WP_Branch_Updater_WordPressState::$fs_mutated_global = new stdClass();
	$assert( ! WordPressCorePackageExecutor::is_direct_filesystem_available( true ), 'non-direct $wp_filesystem introduced during get_filesystem_method() is refused' );
	RAN_WP_Branch_Updater_WordPressState::$fs_mutated_global = null;
	// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Clear standalone fixture $wp_filesystem global.
	$GLOBALS['wp_filesystem'] = null;

	// FS_METHOD constant set to a non-direct value fails closed even when get_filesystem_method() says direct.
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- WordPress defines FS_METHOD.
	define( 'FS_METHOD', 'ftpext' );
	$assert( ! WordPressCorePackageExecutor::is_direct_filesystem_available( true ), 'non-direct FS_METHOD constant is refused' );
	$fs_const_res = $core->install_plugin( $fs_art, 'demo', 'demo' );
	$assert( FailureReason::FILESYSTEM_UNSUPPORTED === $fs_const_res->get_failure(), 'non-direct FS_METHOD fails execute_operation() with FILESYSTEM_UNSUPPORTED' );
} finally {
	// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore standalone fixture $wp_filesystem global.
	$GLOBALS['wp_filesystem']                        = null;
	RAN_WP_Branch_Updater_WordPressState::$fs_method = 'direct';
	$fs_art->cleanup();
}

// Remove temporary fixture tree.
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

echo "PASS WordPress failure reasons, upgrader_pre_download handoff, Template validation, and lock helpers\n";
