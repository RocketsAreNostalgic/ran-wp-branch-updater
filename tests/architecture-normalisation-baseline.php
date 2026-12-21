<?php
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Standalone process-local variables never enter WordPress runtime; declarations remain checked.
declare(strict_types=1);

require dirname( __DIR__ ) . '/vendor/autoload.php';
require_once __DIR__ . '/Support/WordPressErrorStub.php';

use RAN\WPBranchUpdater\V1\Archive\PreparedArchive;
use RAN\WPBranchUpdater\V1\Contract\BranchHost;
use RAN\WPBranchUpdater\V1\Runtime\BranchDeploymentRunner;
use RAN\WPBranchUpdater\V1\Runtime\BranchFailure;
use RAN\WPBranchUpdater\V1\Runtime\BranchTarget;
use RAN\WPBranchUpdater\V1\Runtime\FailureReason;
use RAN\WPBranchUpdater\V1\Runtime\Outcome;
use RAN\WPBranchUpdater\V1\WordPress\WordPressCorePackageExecutor;

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Standalone sequence proof shares its minimal hook state and host double.
final class RAN_WP_Branch_Updater_ArchHooks {
	/** @var array<string,callable> */
	public static array $filters = array();
	/** @var array<string,callable> */
	public static array $actions = array();
}

// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound, Generic.CodeAnalysis.UnusedFunctionParameter.Found, Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- WordPress hook stubs for standalone runner sequence proof.
function add_filter( string $hook_name, callable $callback, int $priority = 10, int $accepted_args = 1 ): bool {
	RAN_WP_Branch_Updater_ArchHooks::$filters[ $hook_name ] = $callback;
	return true;
}
// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound, Generic.CodeAnalysis.UnusedFunctionParameter.Found, Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- WordPress hook stubs for standalone runner sequence proof.
function remove_filter( string $hook_name, callable $callback, int $priority = 10 ): bool {
	unset( RAN_WP_Branch_Updater_ArchHooks::$filters[ $hook_name ] );
	return true;
}
// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound, Generic.CodeAnalysis.UnusedFunctionParameter.Found, Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- WordPress hook stubs for standalone runner sequence proof.
function add_action( string $hook_name, callable $callback, int $priority = 10, int $accepted_args = 1 ): bool {
	RAN_WP_Branch_Updater_ArchHooks::$actions[ $hook_name ] = $callback;
	return true;
}
// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound, Generic.CodeAnalysis.UnusedFunctionParameter.Found, Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- WordPress hook stubs for standalone runner sequence proof.
function remove_action( string $hook_name, callable $callback, int $priority = 10 ): bool {
	unset( RAN_WP_Branch_Updater_ArchHooks::$actions[ $hook_name ] );
	return true;
}
/** @param callable|string|array<int,mixed>|false $callback */
// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound, Generic.CodeAnalysis.UnusedFunctionParameter.Found, Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- WordPress hook stubs for standalone runner sequence proof.
function has_action( string $hook_name, callable|string|array|false $callback = false ): int|false {
	return isset( RAN_WP_Branch_Updater_ArchHooks::$actions[ $hook_name ] ) ? 10 : false;
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Standalone sequence proof host double.
final class RAN_WP_Branch_Updater_ArchHost implements BranchHost {
	/** @var list<string> */
	public array $events = array();

	public Outcome|string|null $finished_outcome = null;
	public ?FailureReason $finished_reason       = null;
	public ?string $finished_detail              = null;
	public bool $finished_cleanup_failed         = false;

	private int $policy_calls = 0;

	/**
	 * @param Closure(): PreparedArchive                              $acquire
	 * @param array{identifier:string,version:string,active:bool}|null $pre_lock
	 * @param array{identifier:string,version:string,active:bool}|null $locked
	 * @param array{identifier:string,version:string,active:bool}|null $installed
	 * @param array{identifier:string,version:string,active:bool}|null $restored
	 */
	public function __construct(
		private Closure $acquire,
		private ?array $pre_lock = array(
			'identifier' => 'demo/demo.php',
			'version'    => '1.0.0',
			'active'     => true,
		),
		private ?array $locked = array(
			'identifier' => 'demo/demo.php',
			'version'    => '1.0.0',
			'active'     => true,
		),
		private ?array $installed = array(
			'identifier' => 'demo/demo.php',
			'version'    => '1.2.3',
			'active'     => true,
		),
		private ?array $restored = array(
			'identifier' => 'demo/demo.php',
			'version'    => '1.0.0',
			'active'     => true,
		),
		private bool $adopted = true,
		private ?Throwable $initial_policy_failure = null,
		private ?Throwable $head_failure = null
	) {}

	public function acquire_archive(): PreparedArchive {
		$this->events[] = 'host.acquire';
		return ( $this->acquire )();
	}

	public function verify_current_head(): void {
		$this->events[] = 'host.verify_head';
		if ( null !== $this->head_failure ) {
			throw $this->head_failure;
		}
	}

	public function read_target( string $phase ): ?array {
		$this->events[] = 'host.read:' . $phase;
		return match ( $phase ) {
			'pre_lock'  => $this->pre_lock,
			'locked'    => $this->locked,
			'installed' => $this->installed,
			'restored'  => $this->restored,
		};
	}

	public function assert_mutation_allowed(): void {
		++$this->policy_calls;
		$this->events[] = 1 === $this->policy_calls ? 'host.policy.initial' : 'host.policy.locked';
		if ( 1 === $this->policy_calls && null !== $this->initial_policy_failure ) {
			throw $this->initial_policy_failure;
		}
	}

	public function adopt_managed( string $identifier ): bool {
		$this->events[] = 'host.adopt:' . $identifier;
		return $this->adopted;
	}

	public function with_lock( callable $operation ): mixed {
		$this->events[] = 'host.lock.enter';
		try {
			return $operation();
		} finally {
			$this->events[] = 'host.lock.exit';
		}
	}

	public function record_resolved_ref( string $ref ): void {
		$this->events[] = 'host.resolved:' . $ref;
	}

	public function mark_mutation_started(): void {
		$this->events[] = 'host.fence';
	}

	public function finish( Outcome|string $outcome, ?FailureReason $reason = null, ?string $detail = null, bool $cleanup_failed = false ): void {
		$label                         = $outcome instanceof Outcome ? $outcome->value : $outcome;
		$this->events[]                = 'host.finish:' . $label;
		$this->finished_outcome        = $outcome;
		$this->finished_reason         = $reason;
		$this->finished_detail         = $detail;
		$this->finished_cleanup_failed = $cleanup_failed;
	}
}

$assert = static function ( bool $actual, string $message ): void {
	if ( ! $actual ) {
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- CLI assertion diagnostics are not HTML; preserve the actual failing fixture detail.
		throw new RuntimeException( 'FAIL: ' . $message );
	}
};

$tmp  = realpath( sys_get_temp_dir() );
$root = ( is_string( $tmp ) ? $tmp : sys_get_temp_dir() ) . '/ran-branch-arch-runner-' . bin2hex( random_bytes( 4 ) );
// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create isolated fixture directory.
mkdir( $root . '/custody', 0700, true );
// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create isolated plugins root.
mkdir( $root . '/plugins', 0700, true );
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- WordPress defines WP_PLUGIN_DIR; needed by WordPressCorePackageExecutor::vcs_filter().
define( 'WP_PLUGIN_DIR', $root . '/plugins' );

$source_zip = $root . '/plugin.zip';
$zip        = new ZipArchive();
$zip->open( $source_zip, ZipArchive::CREATE | ZipArchive::OVERWRITE );
$zip->addFromString( 'repository/demo/demo.php', "<?php\n/*\nPlugin Name: Demo\nVersion: 1.2.3\n*/\n" );
$zip->close();

$make_archive = static fn( BranchTarget $t, string $ref = 'abc123' ): PreparedArchive => PreparedArchive::download_and_validate(
	$ref,
	static function ( string $dest, int $max ) use ( $source_zip ): void {
		unset( $max );
		copy( $source_zip, $dest );
	},
	$t,
	$root . '/custody'
);

$core_success = static function ( string $action, string $type, string $archive_path, ?object $offer ): mixed {
	unset( $offer );
	$extra = array(
		'type'   => $type,
		'action' => $action,
	);
	if ( 'update' === $action ) {
		$extra[ $type ] = 'plugin' === $type ? 'demo/demo.php' : 'demo';
	}
	$pre = RAN_WP_Branch_Updater_ArchHooks::$filters['upgrader_pre_download'] ?? null;
	if ( is_callable( $pre ) ) {
		$reply = $pre( false, $archive_path, null, $extra );
		if ( $reply !== $archive_path ) {
			return $reply;
		}
	}
	$complete = RAN_WP_Branch_Updater_ArchHooks::$actions['upgrader_process_complete'] ?? null;
	if ( is_callable( $complete ) ) {
		$complete( new stdClass(), $extra );
	}
	return true;
};

$target = new BranchTarget( 'plugin', 'demo', 'update', 'demo', 'demo/demo.php' );
$runner = new BranchDeploymentRunner(
	new WordPressCorePackageExecutor( $core_success ),
	$root . '/.maintenance',
	static fn ( BranchTarget $t ): string => $root . '/plugins/' . $t->slug
);

// 1. Exact ordering on successful update.
$host    = new RAN_WP_Branch_Updater_ArchHost( static fn (): PreparedArchive => $make_archive( $target ) );
$outcome = $runner->run( $target, $host );
$assert( Outcome::DEPLOYED === $outcome && Outcome::DEPLOYED === $host->finished_outcome, 'successful update returns Outcome::DEPLOYED' );
$assert(
	array(
		'host.policy.initial',
		'host.read:pre_lock',
		'host.acquire',
		'host.resolved:abc123',
		'host.verify_head',
		'host.lock.enter',
		'host.read:locked',
		'host.policy.locked',
		'host.fence',
		'host.read:installed',
		'host.lock.exit',
		'host.finish:deployed',
	) === $host->events,
	'successful update sequence ordering is exact'
);
$assert( array() === glob( $root . '/custody/*' ), 'successful update cleans up staged archive' );

// 2. Stateless runner can run a second deployment cleanly (install + adopt_managed).
$install_target = new BranchTarget( 'plugin', 'demo', 'install', 'demo', expected_identifier: 'demo/demo.php' );
$install_host   = new RAN_WP_Branch_Updater_ArchHost(
	static fn (): PreparedArchive => $make_archive( $install_target ),
	pre_lock: null,
	locked: null,
	installed: array(
		'identifier' => 'demo/demo.php',
		'version'    => '1.2.3',
		'active'     => false,
	)
);
$install_out    = $runner->run( $install_target, $install_host );
$assert( Outcome::DEPLOYED === $install_out && in_array( 'host.adopt:demo/demo.php', $install_host->events, true ), 'stateless runner executes second deployment and passes installed identifier to adopt_managed' );

// 3. Downgrade blocked unless allow_downgrade=true with matching selected_commit.
$newer = array(
	'identifier' => 'demo/demo.php',
	'version'    => '2.0.0',
	'active'     => true,
);
foreach ( array( 40, 64 ) as $len ) {
	$commit       = str_repeat( 'a', $len );
	$no_downgrade = new BranchTarget( 'plugin', 'demo', 'update', 'demo', 'demo/demo.php', selected_commit: $commit, allow_downgrade: false );
	$blocked_host = new RAN_WP_Branch_Updater_ArchHost( static fn (): PreparedArchive => $make_archive( $no_downgrade, $commit ), pre_lock: $newer, locked: $newer );
	$assert( Outcome::DOWNGRADE_BLOCKED === $runner->run( $no_downgrade, $blocked_host ), 'selected_commit without allow_downgrade still blocks downgrade' );

	$allow_target = new BranchTarget( 'plugin', 'demo', 'update', 'demo', 'demo/demo.php', selected_commit: $commit, allow_downgrade: true );
	$ok_host      = new RAN_WP_Branch_Updater_ArchHost( static fn (): PreparedArchive => $make_archive( $allow_target, $commit ), pre_lock: $newer, locked: $newer );
	$assert( Outcome::DEPLOYED === $runner->run( $allow_target, $ok_host ), 'allow_downgrade=true with matching selected_commit deploys older version' );

	$mismatch_host = new RAN_WP_Branch_Updater_ArchHost( static fn (): PreparedArchive => $make_archive( $allow_target, str_repeat( 'b', $len ) ), pre_lock: $newer, locked: $newer );
	$assert( Outcome::PROVIDER_FAILED === $runner->run( $allow_target, $mismatch_host ) && FailureReason::REF_MISMATCH === $mismatch_host->finished_reason, 'mismatched resolved_ref refuses rollback with REF_MISMATCH' );
}

// 4. Maintenance active pre-mutation and remaining post-mutation via constructor $maintenance_path override.
// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Create temporary maintenance marker in isolated fixture directory.
file_put_contents( $root . '/.maintenance', '<?php $upgrading = time();' );
$maint_host = new RAN_WP_Branch_Updater_ArchHost( static fn (): PreparedArchive => $make_archive( $target ) );
$assert(
	Outcome::DEPLOYMENT_MAINTENANCE_ACTIVE === $runner->run( $target, $maint_host )
		&& FailureReason::PREFLIGHT_MAINTENANCE_ACTIVE === $maint_host->finished_reason
		&& ! in_array( 'host.fence', $maint_host->events, true ),
	'pre-mutation maintenance blocks before fence'
);
// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove maintenance marker.
unlink( $root . '/.maintenance' );

$post_maint_runner = new BranchDeploymentRunner(
	new WordPressCorePackageExecutor(
		static function ( string $action, string $type, string $archive_path, ?object $offer ) use ( $root, $core_success ): mixed {
			$res = $core_success( $action, $type, $archive_path, $offer );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Simulate lingering maintenance file after Core mutation.
			file_put_contents( $root . '/.maintenance', '<?php $upgrading = time();' );
			return $res;
		}
	),
	$root . '/.maintenance',
	static fn ( BranchTarget $t ): string => $root . '/plugins/' . $t->slug
);
$post_maint_host   = new RAN_WP_Branch_Updater_ArchHost( static fn (): PreparedArchive => $make_archive( $target ) );
$assert( Outcome::MAINTENANCE_REMAINING === $post_maint_runner->run( $target, $post_maint_host ), 'post-mutation lingering .maintenance settles as MAINTENANCE_REMAINING' );
// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove lingering maintenance marker.
unlink( $root . '/.maintenance' );

// 5. Postconditions: version mismatch, activation drift, adopt failure, head failure, policy failure.
$assert( Outcome::POLICY_BLOCKED === $runner->run( $target, new RAN_WP_Branch_Updater_ArchHost( static fn (): PreparedArchive => $make_archive( $target ), initial_policy_failure: new RuntimeException( 'blocked' ) ) ), 'initial policy failure is POLICY_BLOCKED' );
$assert( Outcome::PROVIDER_FAILED === $runner->run( $target, new RAN_WP_Branch_Updater_ArchHost( static fn (): PreparedArchive => $make_archive( $target ), head_failure: new RuntimeException( 'head moved' ) ) ), 'head verification failure is PROVIDER_FAILED' );
$assert(
	Outcome::INSTALLED_VERSION_MISMATCH === $runner->run(
		$target,
		new RAN_WP_Branch_Updater_ArchHost(
			static fn (): PreparedArchive => $make_archive( $target ),
			installed: array(
				'identifier' => 'demo/demo.php',
				'version'    => '9.9.9',
				'active'     => true,
			)
		)
	),
	'installed version mismatch is INSTALLED_VERSION_MISMATCH'
);
$assert(
	Outcome::ACTIVATION_STATE_CHANGED === $runner->run(
		$target,
		new RAN_WP_Branch_Updater_ArchHost(
			static fn (): PreparedArchive => $make_archive( $target ),
			installed: array(
				'identifier' => 'demo/demo.php',
				'version'    => '1.2.3',
				'active'     => false,
			)
		)
	),
	'update activation drift is ACTIVATION_STATE_CHANGED'
);
$adopt_fail_host = new RAN_WP_Branch_Updater_ArchHost(
	static fn (): PreparedArchive => $make_archive( $install_target ),
	pre_lock: null,
	locked: null,
	installed: array(
		'identifier' => 'demo/demo.php',
		'version'    => '1.2.3',
		'active'     => false,
	),
	adopted: false
);
$assert( Outcome::PERSISTENCE_UNCERTAIN === $runner->run( $install_target, $adopt_fail_host ) && FailureReason::ADOPT_FAILED === $adopt_fail_host->finished_reason, 'install adopt failure is PERSISTENCE_UNCERTAIN with ADOPT_FAILED' );

// Cleanup temporary fixture tree.
// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Clean up fixture ZIP.
unlink( $source_zip );
// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Clean up fixture custody directory.
rmdir( $root . '/custody' );
// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Clean up fixture plugins directory.
rmdir( $root . '/plugins' );
// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Clean up fixture root directory.
rmdir( $root );

echo "PASS 1.0 runner sequence, stateless reuse, rollback, maintenance, and postconditions\n";
