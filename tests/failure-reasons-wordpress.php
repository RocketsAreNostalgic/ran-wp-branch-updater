<?php
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Standalone process-local variables never enter WordPress runtime; declarations remain checked.
declare(strict_types=1);

require dirname( __DIR__ ) . '/vendor/autoload.php';
require_once __DIR__ . '/Support/WordPressErrorStub.php';

use RAN\WPBranchUpdater\V1\Archive\PreparedArchive;
use RAN\WPBranchUpdater\V1\GitHubFixtureProvider;
use RAN\WPBranchUpdater\V1\Runtime\BranchDeploymentDeclaration;
use RAN\WPBranchUpdater\V1\Runtime\BranchDeploymentLockReleaseFailure;
use RAN\WPBranchUpdater\V1\Runtime\BranchDeploymentLockStorageFailure;
use RAN\WPBranchUpdater\V1\Runtime\CorePackageExecutionFailure;
use RAN\WPBranchUpdater\V1\Runtime\CorePackageExecutionResult;
use RAN\WPBranchUpdater\V1\Runtime\FailureReason;
use RAN\WPBranchUpdater\V1\Runtime\ReasonedFailure;
use RAN\WPBranchUpdater\V1\WordPress\WordPressCorePackageExecutor;
use RAN\WPBranchUpdater\V1\WordPress\WordPressUpdaterLock;

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- This test-only state holder and the WordPress stubs below share one standalone proof.
final class RAN_WP_Branch_Updater_WordPressState {
	public static int $hook_calls     = 0;
	public static int|false $priority = false;
	public static bool $maintenance   = false;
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

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- This test-only database double shares one standalone proof.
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
		$value = array_shift( $this->stored );
		return null === $value ? null : (object) array( 'option_value' => $value );
	}
}

// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound, Generic.CodeAnalysis.UnusedFunctionParameter.Found, Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- WordPress function stubs must retain their native global names and signatures in this standalone proof.
function add_filter( string $hook_name, callable $callback, int $priority = 10, int $accepted_args = 1 ): bool {
	++RAN_WP_Branch_Updater_WordPressState::$hook_calls;
	RAN_WP_Branch_Updater_WordPressState::$filters[ $hook_name ] = $callback;
	return true;
}
// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound, Generic.CodeAnalysis.UnusedFunctionParameter.Found, Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- WordPress function stubs must retain their native global names and signatures in this standalone proof.
function remove_filter( string $hook_name, callable $callback, int $priority = 10 ): bool {
	++RAN_WP_Branch_Updater_WordPressState::$hook_calls;
	unset( RAN_WP_Branch_Updater_WordPressState::$filters[ $hook_name ] );
	return true;
}
// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound, Generic.CodeAnalysis.UnusedFunctionParameter.Found, Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- WordPress function stubs must retain their native global names and signatures in this standalone proof.
function add_action( string $hook_name, callable $callback, int $priority = 10, int $accepted_args = 1 ): bool {
	++RAN_WP_Branch_Updater_WordPressState::$hook_calls;
	return true;
}
// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound, Generic.CodeAnalysis.UnusedFunctionParameter.Found, Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- WordPress function stubs must retain their native global names and signatures in this standalone proof.
function remove_action( string $hook_name, callable $callback, int $priority = 10 ): bool {
	++RAN_WP_Branch_Updater_WordPressState::$hook_calls;
	return true;
}
/** @param callable|string|array<int,mixed>|false $callback */
// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound, Generic.CodeAnalysis.UnusedFunctionParameter.Found, Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- WordPress function stubs must retain their native global names and signatures in this standalone proof.
function has_action( string $hook_name, callable|string|array|false $callback = false ): int|false {
	++RAN_WP_Branch_Updater_WordPressState::$hook_calls;
	return RAN_WP_Branch_Updater_WordPressState::$priority;
}
// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function stubs must retain their native global names and signatures in this standalone proof.
function trailingslashit( string $value ): string {
	return rtrim( $value, '/' ) . '/';
}

$assert = static function ( bool $actual, string $message ): void {
	if ( ! $actual ) {
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- CLI assertion diagnostics are not HTML; preserve the actual failing fixture detail.
		throw new RuntimeException( 'FAIL: ' . $message );
	}
};

$root = rtrim( sys_get_temp_dir(), '/\\' ) . '/branch-reasons-wordpress-' . bin2hex( random_bytes( 8 ) );
foreach ( array( '/wp/wp-admin/includes', '/custody' ) as $directory ) {
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- This standalone fixture owns its isolated temporary directory.
	if ( ! mkdir( $root . $directory, 0700, true ) ) {
		throw new RuntimeException( 'Cannot create WordPress failure reason fixture directory.' );
	}
}
foreach ( array( 'file', 'plugin', 'theme' ) as $include ) {
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Create empty include stubs in this isolated temporary directory.
	file_put_contents( $root . '/wp/wp-admin/includes/' . $include . '.php', "<?php\n" );
}
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- WordPress defines this exact constant; the real default adapter requires it.
define( 'ABSPATH', $root . '/wp/' );
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- WordPress defines this exact constant; update_plugin() VCS filtering requires it.
define( 'WP_PLUGIN_DIR', $root . '/wp/wp-content/plugins' );

$sequence   = 0;
$prepared   = static function ( string $type, array $entries, string $operation = 'install' ) use ( $root, &$sequence ): array {
	$archive_path = sprintf( '%s/fixture-%03d.zip', $root, ++$sequence );
	$zip          = new ZipArchive();
	$zip->open( $archive_path, ZipArchive::CREATE | ZipArchive::OVERWRITE );
	foreach ( $entries as $name => $contents ) {
		$zip->addFromString( $name, $contents );
	}
	$zip->close();
	$declaration = new BranchDeploymentDeclaration( 'wp-reason-' . $sequence, $type, 'demo', 'acme/demo', 'fixture-1', 'main', 'abc123', $operation, 'demo', 'update' === $operation ? ( 'plugin' === $type ? 'demo/demo.php' : 'demo' ) : null );
	$artifact    = PreparedArchive::download_and_validate( ( new GitHubFixtureProvider( $archive_path, 'abc123' ) )->prepare( $declaration ), $declaration, $root . '/custody' );
	return array( $declaration, $artifact );
};
$plugin_zip = array( 'repository/demo/demo.php' => "<?php\n/*\nPlugin Name: Demo\nVersion: 1.2.3\n*/\n" );
$theme_zip  = static fn( string $extra = '' ): array => array( 'repository/demo/style.css' => "/*\nTheme Name: Demo\nVersion: 1.2.3\n" . $extra . "*/\n" );

// WordPress Core execution results.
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
	return $executor->{$method}( $artifact, 'demo', 'demo' );
};
$expectations = array(
	'allow-listed upgrader code'     => array( new WP_Error( 'copy_failed', $secret ), CorePackageExecutionFailure::WORDPRESS_FAILED, 'copy_failed' ),
	'foreign upgrader code'          => array( new WP_Error( 'vendor_specific_code', $secret ), CorePackageExecutionFailure::WORDPRESS_FAILED, null ),
	'code that looks like a secret'  => array( new WP_Error( 'api_key_rejected', $secret ), CorePackageExecutionFailure::WORDPRESS_FAILED, null ),
	'upgrader code with a path'      => array( new WP_Error( '/var/www/copy_failed', $secret ), CorePackageExecutionFailure::WORDPRESS_FAILED, null ),
	'own source failure'             => array( new WP_Error( 'ran_branch_deployment_invalid_package_source', '', 'move_failed' ), CorePackageExecutionFailure::WORDPRESS_FAILED, 'move_failed' ),
	'own source failure with a path' => array( new WP_Error( 'ran_branch_deployment_invalid_package_source', '', '/etc/passwd' ), CorePackageExecutionFailure::WORDPRESS_FAILED, null ),
	'refusal'                        => array( false, CorePackageExecutionFailure::WORDPRESS_REFUSED, null ),
	'exception'                      => array( new RuntimeException( $secret ), CorePackageExecutionFailure::WORDPRESS_UNCERTAIN, 'exception' ),
	'fatal error'                    => array( new Error( $secret ), CorePackageExecutionFailure::WORDPRESS_UNCERTAIN, 'php_error' ),
);
foreach ( $expectations as $label => [$outcome, $failure, $detail] ) {
	$result = $run( $outcome );
	$assert( $failure === $result->get_failure() && $detail === $result->get_detail(), $label . ': core failure ' . $failure->value . ' keeps only its closed detail' );
}
foreach ( array(
	'disk_full_unzip_file',
	'mkdir_failed_ziparchive',
	'mkdir_failed_pclzip',
	'mkdir_failed_copy_dir',
	'copy_failed_ziparchive',
	'copy_failed_pclzip',
	'copy_failed_space',
	'temp_backup_mkdir_failed',
	'temp_backup_move_failed',
	'temp_backup_restore_failed',
	'plugin_update_fatal_error_rollback_failed',
	'plugin_update_fatal_error',
	'locked',
	'unable_to_connect_to_filesystem',
	'unable_to_clear_destination',
) as $expanded_upgrader_code ) {
	$result = $run( new WP_Error( $expanded_upgrader_code, $secret ) );
	$assert( CorePackageExecutionFailure::WORDPRESS_FAILED === $result->get_failure() && $expanded_upgrader_code === $result->get_detail(), 'expanded allow-listed upgrader code passes through: ' . $expanded_upgrader_code );
}

// Request validation and theme-parent causes.
[, $artifact] = $prepared( 'plugin', $plugin_zip );
$core         = new WordPressCorePackageExecutor( static fn(): bool => true );
$before       = RAN_WP_Branch_Updater_WordPressState::$hook_calls;
foreach ( array(
	'bad/slug',
	'.hidden',
	'-demo',
	'_demo',
	'demo.',
	'con',
	'NUL.txt',
	'com1',
	'../demo',
	'..',
	'demo space',
	'demo%20',
	str_repeat( 'a', 192 ),
) as $invalid_slug ) {
	foreach ( array(
		$core->install_plugin( $artifact, $invalid_slug, 'demo' ),
		$core->install_theme( $artifact, $invalid_slug, 'demo' ),
		$core->update_plugin( $artifact, $invalid_slug, 'demo', 'demo/demo.php' ),
		$core->update_theme( $artifact, $invalid_slug, 'demo', 'demo' ),
	) as $result ) {
		$assert( CorePackageExecutionFailure::INVALID_REQUEST === $result->get_failure() && 'input_invalid' === $result->get_detail(), 'an invalid package slug is input_invalid: ' . $invalid_slug );
	}
}
$assert( RAN_WP_Branch_Updater_WordPressState::$hook_calls === $before, 'invalid package slugs refuse before WordPress hook registration' );
$boundary_slug = 'package.' . str_repeat( 'a', 183 );
$refusing_core = new WordPressCorePackageExecutor( static fn(): bool => false );
$result        = $refusing_core->install_plugin( $artifact, $boundary_slug, 'demo' );
$assert( CorePackageExecutionFailure::WORDPRESS_REFUSED === $result->get_failure(), 'a valid 191-byte dotted package slug passes input validation' );
$before = RAN_WP_Branch_Updater_WordPressState::$hook_calls;
foreach ( array( 'other/demo.php', 'Demo/demo.php' ) as $identifier ) {
	$result = $core->update_plugin( $artifact, 'demo', 'demo', $identifier );
	$assert( CorePackageExecutionFailure::INVALID_REQUEST === $result->get_failure() && 'identifier_mismatch' === $result->get_detail(), 'foreign and case-only plugin identifiers are identifier_mismatch' );
}
$result = $core->update_plugin( $artifact, 'demo', 'demo', 'x/demo/demo.php' );
$assert( CorePackageExecutionFailure::INVALID_REQUEST === $result->get_failure() && 'input_invalid' === $result->get_detail(), 'nested multi-level plugin identifiers are input_invalid' );
foreach ( array( 'other', 'Demo', 'x/demo' ) as $identifier ) {
	$result = $core->update_theme( $artifact, 'demo', 'demo', $identifier );
	$assert( CorePackageExecutionFailure::INVALID_REQUEST === $result->get_failure() && 'identifier_mismatch' === $result->get_detail(), 'foreign, case-only and nested theme identifiers are identifier_mismatch' );
}
$assert( RAN_WP_Branch_Updater_WordPressState::$hook_calls === $before, 'mismatched updates refuse before WordPress hook registration or execution' );
$archive_path = $artifact->get_path();
// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Change the fixture archive mode to break custody.
chmod( $archive_path, 0644 );
$result = $core->install_plugin( $artifact, 'demo', 'demo' );
$assert( CorePackageExecutionFailure::INVALID_REQUEST === $result->get_failure() && 'archive_changed_identity' === $result->get_detail(), 'a changed archive identity preserves archive_changed_identity' );
try {
	$artifact->assert_unchanged();
	$assert( false, 'changed custody must be refused' );
} catch ( ReasonedFailure $failure ) {
	$assert( FailureReason::ARCHIVE_CUSTODY_CHANGED->value === $failure->reason && 'identity' === $failure->detail && 'Prepared archive changed before use.' === $failure->getMessage(), 'a changed archive identity is archive_custody_changed with an unchanged message' );
}
// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Restore the fixture archive mode so cleanup can prove the digest cause.
chmod( $archive_path, 0600 );
// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Rewrite the fixture archive bytes in place, keeping size and inode.
file_put_contents( $archive_path, str_repeat( 'x', (int) filesize( $archive_path ) ) );
$result = $core->install_plugin( $artifact, 'demo', 'demo' );
$assert( CorePackageExecutionFailure::INVALID_REQUEST === $result->get_failure() && 'archive_changed_digest' === $result->get_detail(), 'a changed archive digest preserves archive_changed_digest' );
try {
	$artifact->assert_unchanged();
	$assert( false, 'changed bytes must be refused' );
} catch ( ReasonedFailure $failure ) {
	$assert( 'digest' === $failure->detail, 'changed archive bytes are the digest cause' );
}
[, $artifact] = $prepared( 'plugin', $plugin_zip );
$artifact->cleanup();
$result = $core->install_plugin( $artifact, 'demo', 'demo' );
$assert( CorePackageExecutionFailure::INVALID_REQUEST === $result->get_failure() && 'archive_changed_cleaned' === $result->get_detail(), 'a cleaned archive preserves archive_changed_cleaned' );
try {
	$artifact->assert_unchanged();
	$assert( false, 'a cleaned archive must be refused' );
} catch ( ReasonedFailure $failure ) {
	$assert( 'cleaned' === $failure->detail, 'a cleaned archive is the cleaned cause' );
}

// Issue #162: Non-ReasonedFailure custody throws, late get_path() throws (theme_parent_failure / update_offer),
// and pre_download_filter custody throws never leak uncaught or collapse to input_invalid / WORDPRESS_UNCERTAIN.
$plain_custody_artifact = new class() implements \RAN\WPBranchUpdater\V1\Contract\PreparedPackageArtifact {
	public function get_path(): string {
		throw new RuntimeException( 'plain custody path failure' );
	}
	public function get_expected_version(): string {
		return '1.2.3';
	}
	public function assert_unchanged(): void {
		throw new RuntimeException( 'plain custody assert failure' );
	}
};
$plain_custody_result   = $core->install_plugin( $plain_custody_artifact, 'demo', 'demo' );
$assert( CorePackageExecutionFailure::INVALID_REQUEST === $plain_custody_result->get_failure() && 'archive_changed' === $plain_custody_result->get_detail(), 'non-ReasonedFailure custody throw maps to archive_changed rather than input_invalid' );

// Throw on 2nd get_path() (inside theme_parent_failure for theme install, or update_offer for plugin update).
$failing_on_nth_path = static function ( int $fail_at, Throwable $throwable ): \RAN\WPBranchUpdater\V1\Contract\PreparedPackageArtifact {
	return new class( $fail_at, $throwable ) implements \RAN\WPBranchUpdater\V1\Contract\PreparedPackageArtifact {
		private int $path_calls = 0;
		public function __construct( private int $fail_at, private Throwable $throwable ) {}
		public function get_path(): string {
			++$this->path_calls;
			if ( $this->path_calls >= $this->fail_at ) {
				throw $this->throwable;
			}
			return '/nonexistent/path.zip';
		}
		public function get_expected_version(): string {
			return '1.2.3';
		}
		public function assert_unchanged(): void {}
	};
};
$late_theme_custody  = $core->install_theme( $failing_on_nth_path( 2, new ReasonedFailure( 'changed', 'archive_custody_changed', 'identity' ) ), 'demo', 'demo' );
$assert( CorePackageExecutionFailure::INVALID_REQUEST === $late_theme_custody->get_failure() && 'archive_changed_identity' === $late_theme_custody->get_detail(), 'custody throw inside theme_parent_failure is caught with closed custody detail' );
$late_update_theme = $core->update_theme( $failing_on_nth_path( 2, new ReasonedFailure( 'changed', 'archive_custody_changed', 'digest' ) ), 'demo', 'demo', 'demo' );
$assert( CorePackageExecutionFailure::INVALID_REQUEST === $late_update_theme->get_failure() && 'archive_changed_digest' === $late_update_theme->get_detail(), 'custody throw inside update_theme theme_parent_failure is caught with closed custody detail' );
$late_offer_custody = $core->update_plugin( $failing_on_nth_path( 2, new ReasonedFailure( 'changed', 'archive_custody_changed', 'cleaned' ) ), 'demo', 'demo', 'demo/demo.php' );
$assert( CorePackageExecutionFailure::INVALID_REQUEST === $late_offer_custody->get_failure() && 'archive_changed_cleaned' === $late_offer_custody->get_detail(), 'custody throw inside update_offer is caught with closed custody detail' );

// Custody failure inside pre_download_filter() returns a closed WP_Error without throwing across WP hook dispatch,
// so doing_filter('upgrader_pre_download') unwinds cleanly, Core clears .maintenance, and custody detail survives.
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
			// Mirror WP_Upgrader::run() + WP_Hook::apply_filters(): throwing would skip array_pop() and maintenance_mode(false).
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
		'pre_download_filter (' . $pre_download_action . ') unwinds hook stack cleanly and lets Core clear .maintenance'
	);
	$assert(
		CorePackageExecutionFailure::INVALID_REQUEST === $pre_download_result->get_failure() && 'archive_changed_digest' === $pre_download_result->get_detail(),
		'pre_download_filter custody failure (' . $pre_download_action . ') preserves archive_changed_digest instead of WORDPRESS_UNCERTAIN'
	);
	// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Clean up tampered fixture archive.
	unlink( $pre_download_path );
}

// Verify through AdmittedBranchRunner that pre_download_filter custody failure preserves upgrader_failed + archive_changed_digest instead of maintenance_remaining.
[, $runner_custody_artifact]                       = $prepared( 'plugin', $plugin_zip );
$runner_custody_path                               = $runner_custody_artifact->get_path();
RAN_WP_Branch_Updater_WordPressState::$maintenance = false;
$runner_executor_core                              = new WordPressCorePackageExecutor(
	static function ( string $action, string $type, string $archive_path ) use ( $runner_custody_path ): mixed {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Rewrite bytes in place right before upgrader_pre_download runs.
		file_put_contents( $runner_custody_path, str_repeat( 'z', (int) filesize( $runner_custody_path ) ) );
		$filter = RAN_WP_Branch_Updater_WordPressState::$filters['upgrader_pre_download'] ?? null;
		if ( ! is_callable( $filter ) ) {
			throw new RuntimeException( 'Expected upgrader_pre_download filter to be registered.' );
		}
		RAN_WP_Branch_Updater_WordPressState::$maintenance = true;
		$reply = $filter(
			false,
			$archive_path,
			null,
			array(
				'type'   => $type,
				'action' => $action,
				'plugin' => 'demo/demo.php',
			)
		);
		RAN_WP_Branch_Updater_WordPressState::$maintenance = false;
		return $reply;
	}
);
$runner_declaration                                = new BranchDeploymentDeclaration( 'pre-download-runner', 'plugin', 'demo', 'acme/demo', 'fixture-1', 'main', 'abc123', 'update', 'demo', 'demo/demo.php' );
$runner_journal                                    = new class() implements \RAN\WPBranchUpdater\V1\Contract\AdmittedAttemptJournal {
	public function record_resolved_ref( string $ref ): void {
		unset( $ref );
	}
	public function mark_mutation_started(): void {}
	public function finish( string $code ): void {
		unset( $code );
	}
};
$runner_archives                                   = new class( $runner_custody_artifact ) implements \RAN\WPBranchUpdater\V1\Contract\AdmittedArchiveSource {
	public function __construct( private PreparedArchive $artifact ) {}
	public function prepare( BranchDeploymentDeclaration $deployment ): \RAN\WPBranchUpdater\V1\Contract\AdmittedBranchArtifact {
		unset( $deployment );
		return $this->artifact;
	}
	public function verify_current_head(): void {}
};
$runner_target                                     = new class( $root ) implements \RAN\WPBranchUpdater\V1\Contract\AdmittedTargetFacts {
	public function __construct( private string $root ) {}
	public function target_directory( BranchDeploymentDeclaration $deployment ): string {
		return $this->root . '/' . $deployment->slug;
	}
	public function assert_mutation_allowed(): void {}
	public function frozen_target( BranchDeploymentDeclaration $deployment, bool $defer_existing ): array {
		unset( $deployment, $defer_existing );
		return array(
			'identifier' => 'demo/demo.php',
			'version'    => '1.0.0',
			'active'     => false,
		);
	}
	public function maintenance_active(): bool {
		return RAN_WP_Branch_Updater_WordPressState::$maintenance;
	}
	public function recheck_managed( BranchDeploymentDeclaration $deployment ): void {
		unset( $deployment );
	}
	public function installed( BranchDeploymentDeclaration $deployment ): array {
		unset( $deployment );
		return array(
			'identifier' => 'demo/demo.php',
			'version'    => '1.0.0',
			'active'     => false,
		);
	}
	public function baseline_now( BranchDeploymentDeclaration $deployment, array $baseline ): array {
		unset( $deployment );
		return $baseline;
	}
	public function adopt( BranchDeploymentDeclaration $deployment ): bool {
		unset( $deployment );
		return true;
	}
};
$runner_adapter                                    = new class( $runner_executor_core ) implements \RAN\WPBranchUpdater\V1\Contract\AdmittedPackageExecutor {
	public function __construct( private WordPressCorePackageExecutor $executor ) {}
	public function preflight( BranchDeploymentDeclaration $deployment, \RAN\WPBranchUpdater\V1\Contract\AdmittedBranchArtifact $artifact ): void {
		unset( $deployment, $artifact );
	}
	public function execute( BranchDeploymentDeclaration $deployment, ?array $baseline, \RAN\WPBranchUpdater\V1\Contract\AdmittedBranchArtifact $artifact ): CorePackageExecutionResult {
		unset( $baseline );
		if ( ! $artifact instanceof \RAN\WPBranchUpdater\V1\Contract\PreparedPackageArtifact ) {
			throw new RuntimeException( 'Expected prepared package artifact.' );
		}
		return $this->executor->update_plugin( $artifact, $deployment->slug, $deployment->subdirectory, (string) $deployment->installed_identifier );
	}
};
$runner_lock                                       = new class() implements \RAN\WPBranchUpdater\V1\Contract\MutationLock {
	public function run( callable $operation ): mixed {
		return $operation();
	}
};
$runner_deployment                                 = \RAN\WPBranchUpdater\V1\Runtime\BranchUpdater::for_admitted_attempt(
	$runner_declaration,
	$runner_journal,
	$runner_archives,
	$runner_target,
	$runner_adapter,
	$runner_lock
);
$runner_outcome                                    = $runner_deployment->deploy();
$runner_reason                                     = $runner_deployment->last_reason();
$assert(
	'upgrader_failed' === $runner_outcome
		&& ! RAN_WP_Branch_Updater_WordPressState::in_maintenance()
		&& null !== $runner_reason
		&& FailureReason::CORE_INVALID_REQUEST === $runner_reason->reason
		&& 'archive_changed_digest' === $runner_reason->detail,
	'AdmittedBranchRunner preserves upgrader_failed + archive_changed_digest when pre_download_filter catches custody drift'
);
// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Clean up tampered runner fixture archive.
unlink( $runner_custody_path );

// Issue #163: Public theme install/update rejects ZIP directory entries with trailing '/' instead of reading them as style.css.
$dir_style_zip = $root . '/dir-style-entry.zip';
$zip           = new ZipArchive();
$zip->open( $dir_style_zip, ZipArchive::CREATE | ZipArchive::OVERWRITE );
$zip->addFromString( 'repository/demo/style.css/', "/*\nTheme Name: Demo\nTemplate: parent\n*/\n" );
$zip->close();
$dir_style_artifact = new class( $dir_style_zip ) implements \RAN\WPBranchUpdater\V1\Contract\PreparedPackageArtifact {
	public function __construct( private string $path ) {}
	public function get_path(): string {
		return $this->path;
	}
	public function get_expected_version(): string {
		return '1.2.3';
	}
	public function assert_unchanged(): void {}
};
$before             = RAN_WP_Branch_Updater_WordPressState::$hook_calls;
foreach ( array(
	$core->install_theme( $dir_style_artifact, 'demo', 'demo' ),
	$core->update_theme( $dir_style_artifact, 'demo', 'demo', 'demo' ),
) as $dir_style_result ) {
	$assert(
		CorePackageExecutionFailure::INVALID_REQUEST === $dir_style_result->get_failure()
			&& 'theme_archive_invalid' === $dir_style_result->get_detail(),
		'public theme install/update must reject ZIP directory entries with trailing slashes as theme_archive_invalid'
	);
}
$assert( RAN_WP_Branch_Updater_WordPressState::$hook_calls === $before, 'directory-entry style.css refusal happens before WordPress hook registration' );

// wp_get_theme() is not stubbed: a parent theme cannot be looked up here, so theme_parent_missing is covered by the installed WordPress lane.
foreach ( array(
	'parent is itself'               => array( "Template: demo\n", 'theme_parent_invalid' ),
	'parent is itself in other case' => array( "Template: Demo\n", 'theme_parent_invalid' ),
	'parent unknown'                 => array( "Template: parent\n", 'theme_parent_invalid' ),
	'parent zero preserved'          => array( "Template:0\n", 'theme_parent_invalid' ),
	'invalid parent'                 => array( "Template: bad/parent\n", 'theme_archive_invalid' ),
	'duplicate template'             => array( "Template: parent-a\nTemplate: parent-b\n", 'theme_archive_invalid' ),
	'unicode format in template'     => array( "Template: parent\u{200B}\n", 'theme_archive_invalid' ),
) as $label => [$template, $expected_detail] ) {
	[, $artifact] = $prepared( 'theme', $theme_zip( $template ) );
	$core         = new WordPressCorePackageExecutor( static fn(): bool => true );
	$before       = RAN_WP_Branch_Updater_WordPressState::$hook_calls;
	foreach ( array( $core->install_theme( $artifact, 'demo', 'demo' ), $core->update_theme( $artifact, 'demo', 'demo', 'demo' ) ) as $result ) {
		$assert( CorePackageExecutionFailure::INVALID_REQUEST === $result->get_failure() && $expected_detail === $result->get_detail(), 'theme ' . $label . ': ' . $expected_detail );
	}
	$assert( RAN_WP_Branch_Updater_WordPressState::$hook_calls === $before, 'ineligible themes must be refused before WordPress hook registration' );

	// Issue #171: WordPressCorePackageExecutor::preflight() catches ineligible child themes before lock acquisition and mark_mutation_started().
	$preflight_journal  = new class() implements \RAN\WPBranchUpdater\V1\Contract\AdmittedAttemptJournal {
		public int $fences     = 0;
		public string $outcome = '';
		public function record_resolved_ref( string $ref ): void {}
		public function mark_mutation_started(): void {
			++$this->fences;
		}
		public function finish( string $code ): void {
			$this->outcome = $code;
		}
	};
	$preflight_lock     = new class() implements \RAN\WPBranchUpdater\V1\Contract\MutationLock {
		public int $calls = 0;
		public function run( callable $operation ): mixed {
			++$this->calls;
			return $operation();
		}
	};
	$preflight_executor = new class( $core ) implements \RAN\WPBranchUpdater\V1\Contract\AdmittedPackageExecutor {
		public int $executes = 0;
		public function __construct( private WordPressCorePackageExecutor $core ) {}
		public function preflight( BranchDeploymentDeclaration $deployment, \RAN\WPBranchUpdater\V1\Contract\AdmittedBranchArtifact $artifact ): void {
			if ( ! $artifact instanceof PreparedArchive ) {
				throw new RuntimeException( 'Expected prepared archive.' );
			}
			$this->core->preflight( $deployment, $artifact );
		}
		public function execute( BranchDeploymentDeclaration $deployment, ?array $baseline, \RAN\WPBranchUpdater\V1\Contract\AdmittedBranchArtifact $artifact ): CorePackageExecutionResult {
			unset( $deployment, $baseline, $artifact );
			++$this->executes;
			return CorePackageExecutionResult::succeeded();
		}
	};
	$preflight_decl     = new BranchDeploymentDeclaration( 'theme-preflight-' . md5( $label ), 'theme', 'demo', 'acme/demo', 'fixture-1', 'main', 'abc123', 'install', 'demo' );
	$preflight_archives = new class( $artifact ) implements \RAN\WPBranchUpdater\V1\Contract\AdmittedArchiveSource {
		public function __construct( private PreparedArchive $artifact ) {}
		public function prepare( BranchDeploymentDeclaration $deployment ): \RAN\WPBranchUpdater\V1\Contract\AdmittedBranchArtifact {
			unset( $deployment );
			return $this->artifact;
		}
		public function verify_current_head(): void {}
	};
	$preflight_target   = new class( $root ) implements \RAN\WPBranchUpdater\V1\Contract\AdmittedTargetFacts {
		public function __construct( private string $root ) {}
		public function target_directory( BranchDeploymentDeclaration $deployment ): string {
			unset( $deployment );
			return $this->root . '/missing-theme';
		}
		public function assert_mutation_allowed(): void {}
		public function frozen_target( BranchDeploymentDeclaration $deployment, bool $defer_existing ): ?array {
			unset( $deployment, $defer_existing );
			return null;
		}
		public function maintenance_active(): bool {
			return false;
		}
		public function recheck_managed( BranchDeploymentDeclaration $deployment ): void {
			unset( $deployment );
		}
		public function installed( BranchDeploymentDeclaration $deployment ): array {
			unset( $deployment );
			return array(
				'identifier' => 'demo',
				'version'    => '1.2.3',
				'active'     => false,
			);
		}
		public function baseline_now( BranchDeploymentDeclaration $deployment, array $baseline ): ?array {
			unset( $deployment, $baseline );
			return null;
		}
		public function adopt( BranchDeploymentDeclaration $deployment ): bool {
			unset( $deployment );
			return true;
		}
	};
	$preflight_attempt  = \RAN\WPBranchUpdater\V1\Runtime\BranchUpdater::for_admitted_attempt( $preflight_decl, $preflight_journal, $preflight_archives, $preflight_target, $preflight_executor, $preflight_lock );
	$preflight_outcome  = $preflight_attempt->deploy();
	$preflight_reason   = $preflight_attempt->last_reason();
	$assert(
		'preflight_failed' === $preflight_outcome
			&& 'preflight_failed' === $preflight_journal->outcome
			&& 0 === $preflight_lock->calls
			&& 0 === $preflight_journal->fences
			&& 0 === $preflight_executor->executes
			&& null !== $preflight_reason
			&& FailureReason::CORE_INVALID_REQUEST === $preflight_reason->reason
			&& $expected_detail === $preflight_reason->detail,
		'pre-lock theme preflight rejects ' . $label . ' before lock acquisition or mutation fence'
	);
}

$core         = new WordPressCorePackageExecutor();
$update_offer = new ReflectionMethod( $core, 'update_offer' );
foreach ( array(
	'plugin' => $plugin_zip,
	'theme'  => $theme_zip(),
) as $package_type => $entries ) {
	[, $artifact] = $prepared( $package_type, $entries );
	$offer        = $update_offer->invoke( $core, $package_type, $artifact, 'demo', 'plugin' === $package_type ? 'demo/demo.php' : 'demo', 'demo' );
	$assert( is_object( $offer ) && ! property_exists( $offer, 'requires_php' ), 'an absent Requires PHP header leaves the native offer field absent' );
}

$check_result  = new ReflectionMethod( $core, 'is_canonical_installation_result' );
$native_result = array(
	'source'             => 'source',
	'source_files'       => array( 'plugin.php' ),
	'destination'        => 'destination',
	'destination_name'   => 'demo',
	'local_destination'  => 'local',
	'remote_destination' => 'remote',
	'clear_destination'  => false,
);
$assert( true === $check_result->invoke( $core, array_reverse( $native_result ) + array( 'extra' => null ) ), 'installation result accepts reordered and appended fields' );
foreach ( array_keys( $native_result ) as $field ) {
	$incomplete = $native_result;
	unset( $incomplete[ $field ] );
	$assert( false === $check_result->invoke( $core, $incomplete ), 'a required installation result field is missing: ' . $field );
	$assert( false === $check_result->invoke( $core, array_replace( $native_result, array( $field => null ) ) ), 'a required installation result field is malformed: ' . $field );
}
foreach ( array( array( 123 ), array( 'unexpected' => 'plugin.php' ) ) as $source_files ) {
	$assert( false === $check_result->invoke( $core, array_replace( $native_result, array( 'source_files' => $source_files ) ) ), 'source files must be a list of strings' );
}

// Source selection causes.
$remote = $root . '/remote';
foreach ( array( '/remote/source/sub', '/remote/blocked', '/remote/other' ) as $directory ) {
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- This standalone fixture owns its isolated temporary directory.
	mkdir( $root . $directory, 0700, true );
}
$selection = new ReflectionMethod( WordPressCorePackageExecutor::class, 'source_selection_filter' );
$extra     = array(
	'type'   => 'plugin',
	'action' => 'install',
);
$cases     = array(
	'non-string source'    => array( 'demo', null, array( 1, $remote ), 'source_invalid' ),
	'source outside'       => array( 'demo', null, array( $root . '/wp', $remote ), 'source_invalid' ),
	'subdirectory missing' => array( 'demo', 'nope', array( $remote . '/source', $remote ), 'subdirectory_missing' ),
	'destination exists'   => array( 'blocked', null, array( $remote . '/source', $remote ), 'destination_exists' ),
	'move failed'          => array( 'fresh', null, array( $remote . '/source', $remote ), 'move_failed' ),
);
foreach ( $cases as $label => [$slug, $subdirectory, $arguments, $expected_detail] ) {
	$filter       = $selection->invoke( new WordPressCorePackageExecutor(), $slug, $subdirectory, 'plugin', 'install', null );
	$source_error = $filter( $arguments[0], $arguments[1], null, $extra );
	$assert( $source_error instanceof WP_Error && 'ran_branch_deployment_invalid_package_source' === $source_error->get_error_code() && $expected_detail === $source_error->get_error_data() && '' === $source_error->get_error_message(), 'source selection ' . $label . ': ' . $expected_detail );
}

$database = new RAN_WP_Branch_Updater_WordPressDatabase();
// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Standalone CLI fixture models the WordPress database global.
$wpdb  = $database;
$stale = (string) ( time() - 7200 );
foreach ( array(
	'live token'                       => array( array( (string) time() ), array( 0 ), array(), FailureReason::LOCK_HELD ),
	'max int64 token'                  => array( array( (string) PHP_INT_MAX ), array( 0 ), array(), FailureReason::LOCK_HELD ),
	'malformed token'                  => array( array( 'abc' ), array( 0 ), array(), FailureReason::LOCK_TOKEN_INVALID ),
	'empty stored token'               => array( array( '' ), array( 0 ), array(), FailureReason::LOCK_TOKEN_INVALID ),
	'zero token'                       => array( array( '0' ), array( 0 ), array(), FailureReason::LOCK_TOKEN_INVALID ),
	'leading zero token'               => array( array( '0' . time() ), array( 0 ), array(), FailureReason::LOCK_TOKEN_INVALID ),
	'int64 overflow token'             => array( array( '9223372036854775808' ), array( 0 ), array(), FailureReason::LOCK_TOKEN_INVALID ),
	'int64 overflow fraction'          => array( array( '9223372036854775808.' . str_repeat( '0', 27 ) ), array( 0 ), array(), FailureReason::LOCK_TOKEN_INVALID ),
	'20-digit token'                   => array( array( '1' . str_repeat( '0', 19 ) ), array( 0 ), array(), FailureReason::LOCK_TOKEN_INVALID ),
	'400-digit INF token'              => array( array( str_repeat( '9', 400 ) ), array( 0 ), array(), FailureReason::LOCK_TOKEN_INVALID ),
	'competing takeover'               => array( array( $stale, (string) time() ), array( 0, 0 ), array( 0 ), FailureReason::LOCK_HELD ),
	'lost reinsert'                    => array( array( $stale, (string) time() ), array( 0, 0, 0 ), array( 1 ), FailureReason::LOCK_HELD ),
	'stale release failed'             => array( array( $stale, $stale, $stale, $stale ), array( 0, 0, 0 ), array( 0, 0, 0 ), FailureReason::LOCK_STALE_RELEASE_FAIL ),
	'stale release lost last attempt'  => array( array( $stale, $stale, $stale, (string) time() ), array( 0, 0, 0 ), array( 0, 0, 0 ), FailureReason::LOCK_HELD ),
	'stale release invalid last check' => array( array( $stale, $stale, $stale, 'malformed' ), array( 0, 0, 0 ), array( 0, 0, 0 ), FailureReason::LOCK_TOKEN_INVALID ),
	'stale release vanished on retry'  => array( array( $stale, null, null ), array( 0, 0, 0 ), array( 0 ), FailureReason::LOCK_HELD ),
	'stale reinsert failed'            => array( array( $stale, $stale, $stale, $stale ), array( 0, 0, 0, 0, 0, 0 ), array( 1, 1, 1 ), FailureReason::LOCK_STALE_REINSERT_FAIL ),
	'stale reinsert vanished final'    => array( array( $stale, $stale, $stale, null ), array( 0, 0, 0, 0, 0, 0 ), array( 1, 1, 1 ), FailureReason::LOCK_STALE_REINSERT_FAIL ),
	'stale reinsert lost last attempt' => array( array( $stale, $stale, $stale, (string) time() ), array( 0, 0, 0, 0, 0, 0 ), array( 1, 1, 1 ), FailureReason::LOCK_HELD ),
	'bounded retry budget'             => array( array( null, null, null ), array( 0, 0, 0 ), array(), FailureReason::LOCK_HELD ),
) as $label => [$stored, $inserts, $deletes, $expected_reason] ) {
	$database->stored  = $stored;
	$database->inserts = $inserts;
	$database->deletes = $deletes;
	try {
		( new WordPressUpdaterLock() )->acquire();
		$assert( false, 'contention must refuse: ' . $label );
	} catch ( ReasonedFailure $failure ) {
		$assert( $expected_reason->value === $failure->reason && 'WordPress updater is already running.' === $failure->getMessage(), 'updater lock ' . $label . ': ' . $expected_reason->value );
	}
}
foreach ( array( 'selected_commit_unsupported', 'repository_mismatch', 'provider_error', 'preflight_multisite', 'preflight_file_mods_disabled', 'preflight_filesystem_not_direct' ) as $pruned_reason ) {
	$assert( null === FailureReason::tryFrom( $pruned_reason ), 'unused FailureReason case must remain pruned: ' . $pruned_reason );
}
// Issue #163: Overflowing / leading-zero tokens are not reported as current_token(), and stale $wpdb->last_error is cleared before lock queries.
foreach ( array( str_repeat( '9', 400 ), '9223372036854775808', '0' . time(), '0' ) as $invalid_current ) {
	$database->stored     = array( $invalid_current );
	$database->last_error = 'stale prior unrelated error';
	$assert( null === ( new WordPressUpdaterLock() )->current_token(), 'invalid or overflowing token is never a current_token(): ' . substr( $invalid_current, 0, 24 ) );
	$assert( '' === $database->current_last_error(), 'stale last_error is cleared before current_token() read' );
}
$database->stored     = array( (string) PHP_INT_MAX );
$database->last_error = 'stale prior unrelated error';
$assert( (string) PHP_INT_MAX === ( new WordPressUpdaterLock() )->current_token(), 'PHP_INT_MAX token stays valid via integer comparison' );
$database->inserts    = array( 1 );
$database->last_error = 'stale prior unrelated error';
$assert( is_numeric( ( new WordPressUpdaterLock() )->acquire() ) && '' === $database->current_last_error(), 'stale last_error is cleared before acquire()' );
foreach ( array(
	array( array( null ), array() ),
	array( array( $stale, null ), array( 0 ) ),
) as [$stored, $deletes] ) {
	$database->stored  = $stored;
	$database->deletes = $deletes;
	$database->inserts = array_merge( array_fill( 0, count( $stored ), 0 ), array( 1 ) );
	$assert( is_numeric( ( new WordPressUpdaterLock() )->acquire() ), 'a clean release during acquisition allows a bounded retry' );
}
$database->inserts = array( 0, 1 );
$database->stored  = array( $stale );
$database->deletes = array( 1 );
$overridden_lock   = new class() extends WordPressUpdaterLock {
	/** @var list<string> */
	public array $released = array();
	public function release( string $token ): bool {
		$this->released[] = $token;
		return parent::release( $token );
	}
};
$assert( is_numeric( $overridden_lock->acquire() ) && array( $stale ) === $overridden_lock->released, 'stale reclamation invokes the override with the observed token' );

$database->inserts = array( 0 );
$database->stored  = array( $stale );
$database->deletes = array( false );
try {
	( new WordPressUpdaterLock() )->acquire();
	$assert( false, 'database failure must escape' );
} catch ( BranchDeploymentLockStorageFailure ) {
	$assert( true, 'a lock storage failure keeps its own type; the runner maps it to lock_storage' );
}
// Issue #162: Lost ownership (0 deleted) throws BranchDeploymentLockReleaseFailure; DB failure (false or raw exception) preserves BranchDeploymentLockStorageFailure.
$database->inserts = array( 1 );
$database->deletes = array( 0 );
$primary           = new RuntimeException( 'Primary fixture failure.' );
try {
	( new WordPressUpdaterLock() )->run(
		static function () use ( $primary ): never {
			throw $primary;
		}
	);
	$assert( false, 'a failed lock release must escape' );
} catch ( BranchDeploymentLockReleaseFailure $failure ) {
	$assert( $failure->getPrevious() === $primary && FailureReason::LOCK_RELEASE === $failure->reason(), 'lost lock ownership throws LOCK_RELEASE and keeps the primary exception as its cause' );
}
$database->inserts = array( 1 );
$database->deletes = array( false );
try {
	( new WordPressUpdaterLock() )->run(
		static function () use ( $primary ): never {
			throw $primary;
		}
	);
	$assert( false, 'a storage failure during lock release must escape' );
} catch ( BranchDeploymentLockStorageFailure $failure ) {
	$assert( $failure->getPrevious() === $primary && FailureReason::LOCK_STORAGE === $failure->reason(), 'storage failure during lock release preserves LOCK_STORAGE and the primary exception' );
}
$database->inserts = array( 1 );
$database->deletes = array( false );
try {
	( new WordPressUpdaterLock() )->run( static fn(): bool => true );
	$assert( false, 'a storage failure during lock release after success must escape as LOCK_STORAGE' );
} catch ( BranchDeploymentLockStorageFailure $failure ) {
	$assert( null === $failure->getPrevious() && FailureReason::LOCK_STORAGE === $failure->reason(), 'storage failure during lock release after success preserves LOCK_STORAGE' );
}

// Raw $wpdb exceptions in query(), get_row(), and prepare() become BranchDeploymentLockStorageFailure rather than degrading to lock_unavailable or LOCK_RELEASE.
$raw_db_error            = new RuntimeException( 'mysqli connection lost' );
$database->query_failure = $raw_db_error;
try {
	( new WordPressUpdaterLock() )->acquire();
	$assert( false, 'raw query exception during acquire must become LOCK_STORAGE' );
} catch ( BranchDeploymentLockStorageFailure $failure ) {
	$assert( $failure->getPrevious() === $raw_db_error, 'raw query exception during acquire wraps into BranchDeploymentLockStorageFailure' );
}
$database->inserts         = array( 0 );
$database->get_row_failure = $raw_db_error;
try {
	( new WordPressUpdaterLock() )->acquire();
	$assert( false, 'raw get_row exception during acquire must become LOCK_STORAGE' );
} catch ( BranchDeploymentLockStorageFailure $failure ) {
	$assert( $failure->getPrevious() === $raw_db_error, 'raw get_row exception during acquire wraps into BranchDeploymentLockStorageFailure' );
}
$database->prepare_failure = $raw_db_error;
try {
	( new WordPressUpdaterLock() )->current_token();
	$assert( false, 'raw prepare exception during current_token must become LOCK_STORAGE' );
} catch ( BranchDeploymentLockStorageFailure $failure ) {
	$assert( $failure->getPrevious() === $raw_db_error, 'raw prepare exception during current_token wraps into BranchDeploymentLockStorageFailure' );
}
$database->inserts = array( 1 );
try {
	( new WordPressUpdaterLock() )->run(
		static function () use ( $database, $raw_db_error ): bool {
			$database->query_failure = $raw_db_error;
			return true;
		}
	);
	$assert( false, 'raw query exception during run() release must become LOCK_STORAGE' );
} catch ( BranchDeploymentLockStorageFailure $failure ) {
	$assert( $failure->getPrevious() === $raw_db_error && FailureReason::LOCK_STORAGE === $failure->reason(), 'raw query exception during run() release preserves LOCK_STORAGE instead of LOCK_RELEASE' );
}

// Remove only this fixture's temporary tree.
foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST ) as $entry ) {
	if ( $entry->isDir() ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove only this fixture's empty directories.
		rmdir( $entry->getPathname() );
	} else {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Delete only this fixture's temporary files.
		unlink( $entry->getPathname() );
	}
}
// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove only this fixture's empty root.
rmdir( $root );

echo "PASS WordPress failure reasons\n";
