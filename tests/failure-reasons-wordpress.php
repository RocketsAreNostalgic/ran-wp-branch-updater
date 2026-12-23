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
	public static string $fs_method          = 'direct';
	public static ?object $fs_mutated_global = null;
	/** @var array<string,callable> */
	public static array $filters = array();
	/** @var list<string> */
	public static array $current_filters = array();
	public static function in_maintenance(): bool {
		return self::$maintenance;
	}
	/** @return list<string> */
	public static function active_filters(): array {
		return self::$current_filters;
	}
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

// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound, Generic.CodeAnalysis.UnusedFunctionParameter.Found, Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- WordPress function stubs.
function add_filter( string $hook_name, callable $callback, int $priority = 10, int $accepted_args = 1 ): bool {
	++RAN_WP_Branch_Updater_WordPressState::$hook_calls;
	RAN_WP_Branch_Updater_WordPressState::$filters[ $hook_name ] = $callback;
	return true;
}
// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound, Generic.CodeAnalysis.UnusedFunctionParameter.Found, Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- WordPress function stubs.
function remove_filter( string $hook_name, callable $callback, int $priority = 10 ): bool {
	++RAN_WP_Branch_Updater_WordPressState::$hook_calls;
	unset( RAN_WP_Branch_Updater_WordPressState::$filters[ $hook_name ] );
	return true;
}
// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound, Generic.CodeAnalysis.UnusedFunctionParameter.Found, Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- WordPress function stubs.
function add_action( string $hook_name, callable $callback, int $priority = 10, int $accepted_args = 1 ): bool {
	++RAN_WP_Branch_Updater_WordPressState::$hook_calls;
	return true;
}
// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound, Generic.CodeAnalysis.UnusedFunctionParameter.Found, Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- WordPress function stubs.
function remove_action( string $hook_name, callable $callback, int $priority = 10 ): bool {
	++RAN_WP_Branch_Updater_WordPressState::$hook_calls;
	return true;
}
/** @param callable|string|array<int,mixed>|false $callback */
// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound, Generic.CodeAnalysis.UnusedFunctionParameter.Found, Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- WordPress function stubs.
function has_action( string $hook_name, callable|string|array|false $callback = false ): int|false {
	++RAN_WP_Branch_Updater_WordPressState::$hook_calls;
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

// Live or malformed core_updater.lock blocks acquisition with LOCK_HELD / LOCK_TOKEN_INVALID before any insert.
foreach ( array(
	'live core lock'    => array( (string) time(), FailureReason::LOCK_HELD ),
	'corrupt core lock' => array( 'not-a-token', FailureReason::LOCK_TOKEN_INVALID ),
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

	// Transient filter clones without mutating cached transient, detaches on pre_download handoff; auto-update is scoped to exact offer; vcs_filter only attaches with opt-in.
	$transient_observed = false;
	$transient_detached = false;
	$auto_scoped        = false;
	$vcs_attached_off   = false;
	$scope_exec         = new WordPressCorePackageExecutor(
		static function ( string $action, string $type, string $archive_path, ?object $offer ) use ( &$transient_observed, &$transient_detached, &$auto_scoped, &$vcs_attached_off ): mixed {
			$vcs_attached_off = isset( RAN_WP_Branch_Updater_WordPressState::$filters['automatic_updates_is_vcs_checkout'] );
			$tf               = RAN_WP_Branch_Updater_WordPressState::$filters['site_transient_update_plugins'] ?? null;
			if ( is_callable( $tf ) ) {
				$cached             = (object) array( 'response' => array( 'other/other.php' => (object) array( 'new_version' => '9.0.0' ) ) );
				$filtered           = $tf( $cached );
				$transient_observed = $filtered !== $cached && isset( $filtered->response['demo/demo.php'], $filtered->response['other/other.php'] ) && ! isset( $cached->response['demo/demo.php'] );
			}
			$auto_disabled = RAN_WP_Branch_Updater_WordPressState::$filters['automatic_updater_disabled'] ?? null;
			$auto_plugin   = RAN_WP_Branch_Updater_WordPressState::$filters['auto_update_plugin'] ?? null;
			if ( is_callable( $auto_disabled ) && is_callable( $auto_plugin ) && null !== $offer ) {
				$auto_scoped = false === $auto_disabled()
					&& true === $auto_plugin( false, $offer )
					&& false === $auto_plugin( false, (object) array( 'slug' => 'other' ) );
			}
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
			$transient_detached = ! isset( RAN_WP_Branch_Updater_WordPressState::$filters['site_transient_update_plugins'] );
			return false;
		}
	);
	$scope_exec->update_plugin( $harden_art, 'demo', 'demo', 'demo/demo.php' );
	$assert( $transient_observed && $transient_detached && $auto_scoped && ! $vcs_attached_off, 'transient clones & detaches on handoff, auto_update scopes to exact offer, and vcs_filter stays off by default' );

	$vcs_attached_on = false;
	$vcs_exec        = new WordPressCorePackageExecutor(
		static function () use ( &$vcs_attached_on ): mixed {
			$vcs_attached_on = isset( RAN_WP_Branch_Updater_WordPressState::$filters['automatic_updates_is_vcs_checkout'] );
			return false;
		}
	);
	$vcs_exec->update_plugin( $harden_art, 'demo', 'demo', 'demo/demo.php', true );
	$assert( $vcs_attached_on, 'vcs_filter attaches when allow_parent_vcs_checkout is true' );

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
