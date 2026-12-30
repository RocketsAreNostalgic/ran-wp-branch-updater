<?php
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Standalone process-local variables never enter WordPress runtime; declarations remain checked.
/**
 * Standalone single-site, multisite, and multi-network WordPressUpdaterLock scope proofs.
 *
 * Covers options-table selection, core_updater.lock respect, cache invalidation, token pinning
 * across site switches, unsafe $wpdb->base_prefix fail-closed handling, and retain_lock() signals.
 */

declare(strict_types=1);

require dirname( __DIR__ ) . '/vendor/autoload.php';

use RAN\WPBranchUpdater\V1\Runtime\BranchFailure;
use RAN\WPBranchUpdater\V1\Runtime\FailureReason;
use RAN\WPBranchUpdater\V1\Tests\Support\TestWorkspace;
use RAN\WPBranchUpdater\V1\WordPress\WordPressUpdaterLock;

/** Site, network and object-cache state shared by the WordPress function doubles. */
final class RAN_WP_Branch_Updater_LockScopeState {
	public static bool $multisite       = false;
	public static int $blog_id          = 1;
	public static int $cache_blog_id    = 1;
	public static int $previous_blog_id = 1;
	public static int $main_network     = 1;
	/** @var array<int, int> Main site by network ID. */
	public static array $main_sites = array( 1 => 1 );
	/** @var list<string> Cache deletions as "blog:key". */
	public static array $deleted              = array();
	public static ?Throwable $cache_failure   = null;
	public static ?Throwable $switch_failure  = null;
	public static ?Throwable $network_failure = null;

	/** @param array<int, int> $main_sites */
	public static function reset( bool $multisite, int $blog_id = 1, array $main_sites = array( 1 => 1 ) ): void {
		self::$multisite       = $multisite;
		self::$main_network    = 1;
		self::$main_sites      = $main_sites;
		self::$cache_failure   = null;
		self::$switch_failure  = null;
		self::$network_failure = null;
		self::enter( $blog_id );
	}

	/** Model switch_to_blog(): the current site and its cache scope move together. */
	public static function enter( int $blog_id ): void {
		self::$blog_id       = $blog_id;
		self::$cache_blog_id = $blog_id;
		self::$deleted       = array();
	}
}

/** Object cache that supports WordPress's cache-only site switch. */
// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Test-only object cache double.
final class RAN_WP_Branch_Updater_LockScopeCache {
	public function switch_to_blog( int $blog_id ): void {
		RAN_WP_Branch_Updater_LockScopeState::$cache_blog_id = $blog_id;
		$failure = RAN_WP_Branch_Updater_LockScopeState::$switch_failure;
		if ( null !== $failure ) {
			RAN_WP_Branch_Updater_LockScopeState::$switch_failure = null;
			throw $failure;
		}
	}
}

/** Database double that keeps one lock row per options table. */
// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Test-only database double.
class RAN_WP_Branch_Updater_LockScopeDatabase {
	public string $options     = 'wp_options';
	public string $base_prefix = 'wp_';
	public string $last_error  = '';
	/** Table whose next query fails. */
	public ?string $failing_table = null;
	/** Throwable raised by the next get_row() call. */
	public ?Throwable $get_row_failure = null;
	/** @var array<string, string> Lock row value by table. */
	public array $rows = array();
	/** @var array<string, string> Core upgrade lock value by table. */
	public array $core_rows = array();
	/** @var list<string> */
	public array $tables = array();
	public function prepare( string $query, string ...$arguments ): string {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Standalone CLI fixture has no wp_json_encode().
		return json_encode( array( strtok( $query, ' ' ), ...$arguments ), JSON_THROW_ON_ERROR );
	}
	public function query( string $sql ): int|false {
		[ $verb, $table, $name, $token ] = $this->decode( $sql );
		if ( 'auto_updater.lock' !== $name || $this->fails( $table ) ) {
			return false;
		}
		if ( 'INSERT' === $verb ) {
			if ( isset( $this->rows[ $table ] ) ) {
				return 0;
			}
			$this->rows[ $table ] = $token;
			return 1;
		}
		if ( ( $this->rows[ $table ] ?? null ) !== $token ) {
			return 0;
		}
		unset( $this->rows[ $table ] );
		return 1;
	}
	public function get_row( string $sql ): ?object {
		if ( null !== $this->get_row_failure ) {
			$failure               = $this->get_row_failure;
			$this->get_row_failure = null;
			throw $failure;
		}
		[ , $table, $name ] = $this->decode( $sql );
		if ( $this->fails( $table ) ) {
			return null;
		}
		$store = 'core_updater.lock' === $name ? $this->core_rows : $this->rows;
		if ( ! isset( $store[ $table ] ) ) {
			return null;
		}
		return (object) array( 'option_value' => $store[ $table ] );
	}
	private function fails( string $table ): bool {
		$this->tables[] = $table;
		if ( $table !== $this->failing_table ) {
			return false;
		}
		$this->failing_table = null;
		$this->last_error    = 'Fixture database failure.';
		return true;
	}
	/** @return array{string, string, string, string} */
	private function decode( string $sql ): array {
		$parts = json_decode( $sql, true, 8, JSON_THROW_ON_ERROR );
		return array( $parts[0], $parts[1], $parts[2], $parts[3] ?? '' );
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Test-only database double with WordPress's prefix lookup.
final class RAN_WP_Branch_Updater_LockScopePrefixDatabase extends RAN_WP_Branch_Updater_LockScopeDatabase {
	public function get_blog_prefix( int $blog_id ): string {
		return $this->base_prefix . ( 1 === $blog_id ? '' : $blog_id . '_' );
	}
}

// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function stub.
function is_multisite(): bool {
	return RAN_WP_Branch_Updater_LockScopeState::$multisite;
}
// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function stub.
function get_current_blog_id(): int {
	return RAN_WP_Branch_Updater_LockScopeState::$blog_id;
}
// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function stub.
function get_main_network_id(): int {
	if ( null !== RAN_WP_Branch_Updater_LockScopeState::$network_failure ) {
		throw RAN_WP_Branch_Updater_LockScopeState::$network_failure;
	}
	return RAN_WP_Branch_Updater_LockScopeState::$main_network;
}
// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function stub.
function get_main_site_id( ?int $network_id = null ): int {
	return RAN_WP_Branch_Updater_LockScopeState::$main_sites[ $network_id ?? 0 ] ?? 0;
}
// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function stub.
function switch_to_blog( int $blog_id ): bool {
	RAN_WP_Branch_Updater_LockScopeState::$previous_blog_id = RAN_WP_Branch_Updater_LockScopeState::$blog_id;
	RAN_WP_Branch_Updater_LockScopeState::$blog_id          = $blog_id;
	RAN_WP_Branch_Updater_LockScopeState::$cache_blog_id    = $blog_id;
	return true;
}
// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function stub.
function restore_current_blog(): bool {
	RAN_WP_Branch_Updater_LockScopeState::$blog_id       = RAN_WP_Branch_Updater_LockScopeState::$previous_blog_id;
	RAN_WP_Branch_Updater_LockScopeState::$cache_blog_id = RAN_WP_Branch_Updater_LockScopeState::$previous_blog_id;
	return true;
}
// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function stub.
function wp_cache_delete( string $key, string $group ): bool {
	if ( null !== RAN_WP_Branch_Updater_LockScopeState::$cache_failure ) {
		throw RAN_WP_Branch_Updater_LockScopeState::$cache_failure;
	}
	RAN_WP_Branch_Updater_LockScopeState::$deleted[] = RAN_WP_Branch_Updater_LockScopeState::$cache_blog_id . ':' . $group . ':' . $key;
	return true;
}

$fails  = static function ( callable $operation ): ?BranchFailure {
	try {
		$operation();
	} catch ( BranchFailure $failure ) {
		return $failure;
	}
	return null;
};
$cached = static fn ( int $blog_id ): array => array( $blog_id . ':options:auto_updater.lock', $blog_id . ':options:notoptions' );
$stale  = ( time() - 7200 ) . '.' . str_repeat( '1', 27 );

// 1. Single-site keeps $wpdb->options and the current cache scope.
RAN_WP_Branch_Updater_LockScopeState::reset( false );
$database          = new RAN_WP_Branch_Updater_LockScopePrefixDatabase();
$database->options = 'custom_options';
// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Standalone CLI fixture models WordPress $wpdb global.
$wpdb  = $database;
$lock  = new WordPressUpdaterLock();
$token = $lock->acquire();
TestWorkspace::assert_that( array( 'custom_options' => $token ) === $database->rows && $token === $lock->current_token(), 'single-site acquires and reads $wpdb->options' );
TestWorkspace::assert_that( $lock->verify( $token ) && ! $lock->verify( $stale ), 'single-site verify() accepts the active token and rejects an expired token' );
$database->failing_table = 'custom_options';
$failure                 = $fails( static fn () => $lock->verify( $token ) );
TestWorkspace::assert_that( null !== $failure && $failure->ambiguous && FailureReason::LOCK_STORAGE === $failure->reason, 'verify() translates database last_error into ambiguous LOCK_STORAGE' );
$database->last_error      = '';
$verify_cause              = new RuntimeException( 'Fixture verify query failure.' );
$database->get_row_failure = $verify_cause;
$failure                   = $fails( static fn () => $lock->verify( $token ) );
TestWorkspace::assert_that( null !== $failure && $failure->ambiguous && FailureReason::LOCK_STORAGE === $failure->reason && $verify_cause === $failure->getPrevious(), 'verify() translates thrown database errors into ambiguous LOCK_STORAGE' );
TestWorkspace::assert_that( $cached( 1 ) === RAN_WP_Branch_Updater_LockScopeState::$deleted, 'single-site invalidates the current cache scope' );
TestWorkspace::assert_that( ! $lock->release( $stale ) && $token === $lock->current_token(), 'single-site release needs the exact token' );
TestWorkspace::assert_that( $lock->release( $token ) && array() === $database->rows && ! $lock->verify( $token ), 'single-site release removes the row and verify() returns false' );
$database->rows['custom_options'] = $stale;
$token                            = $lock->acquire();
TestWorkspace::assert_that( $token !== $stale && $lock->release( $token ), 'single-site reclaims an expired row' );
TestWorkspace::assert_that( array( 'custom_options' ) === array_values( array_unique( $database->tables ) ), 'single-site touches only $wpdb->options' );

// A live or corrupt core_updater.lock blocks acquisition without deleting Core's row; an expired core_updater.lock (>= 900s) is ignored.
$read_rows                             = static fn (): array => $database->rows;
$read_core                             = static fn (): array => $database->core_rows;
$database->core_rows['custom_options'] = (string) time();
$failure                               = $fails( static fn () => $lock->acquire() );
TestWorkspace::assert_that( null !== $failure && ! $failure->ambiguous && FailureReason::CORE_LOCK_HELD === $failure->reason && array() === $read_rows(), 'live core_updater.lock blocks acquisition with CORE_LOCK_HELD' );
$database->core_rows['custom_options'] = 'corrupt-core-lock';
$failure                               = $fails( static fn () => $lock->acquire() );
TestWorkspace::assert_that( null !== $failure && ! $failure->ambiguous && FailureReason::CORE_LOCK_INVALID === $failure->reason && 'corrupt-core-lock' === ( $read_core()['custom_options'] ?? null ), 'corrupt core_updater.lock fails closed with CORE_LOCK_INVALID without deleting it' );
$expired_core                          = (string) ( time() - WordPressUpdaterLock::CORE_TIMEOUT );
$database->core_rows['custom_options'] = $expired_core;
$token                                 = $lock->acquire();
TestWorkspace::assert_that( $lock->release( $token ) && hash_equals( $expired_core, (string) ( $read_core()['custom_options'] ?? '' ) ), 'expired core_updater.lock allows acquisition without deleting Core row' );
unset( $database->core_rows['custom_options'] );

// An object cache without a site switch still has the main-site cache cleared, through a full site switch.
RAN_WP_Branch_Updater_LockScopeState::reset( true, 2, array( 1 => 5 ) );
// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Standalone CLI fixture models WordPress $wpdb global.
$wpdb = new RAN_WP_Branch_Updater_LockScopePrefixDatabase();
foreach ( array( 'missing function', 'WordPress 7.0 compatibility function' ) as $label ) {
	RAN_WP_Branch_Updater_LockScopeState::enter( 2 );
	$token = $lock->acquire();
	TestWorkspace::assert_that( $cached( 5 ) === RAN_WP_Branch_Updater_LockScopeState::$deleted, 'the site-switch fallback clears the main-site cache: ' . $label );
	TestWorkspace::assert_that( 2 === RAN_WP_Branch_Updater_LockScopeState::$blog_id && 2 === RAN_WP_Branch_Updater_LockScopeState::$cache_blog_id, 'the site-switch fallback restores site 2: ' . $label );
	TestWorkspace::assert_that( $lock->release( $token ), 'the site-switch fallback releases: ' . $label );
	if ( ! function_exists( 'wp_cache_switch_to_blog' ) ) {
		// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Models WordPress 7.0's cache-compat.php.
		function wp_cache_switch_to_blog( int $blog_id ): void {
			global $wp_object_cache;
			if ( is_object( $wp_object_cache ) && method_exists( $wp_object_cache, 'switch_to_blog' ) ) {
				$wp_object_cache->switch_to_blog( $blog_id );
				return;
			}
			// WordPress rebuilds the cache for the current site, whatever site was asked for.
			RAN_WP_Branch_Updater_LockScopeState::$cache_blog_id = RAN_WP_Branch_Updater_LockScopeState::$blog_id;
		}
	}
}

// Every later case uses an object cache with the cache-only switch.
// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Standalone CLI fixture models WordPress's object cache global.
$wp_object_cache = new RAN_WP_Branch_Updater_LockScopeCache();

// 2. Every site shares the main network's main-site row, whatever that site's ID and whichever network is current.
foreach ( array(
	'main site 1'            => array( array( 1 => 1 ), 1, 'wp_options' ),
	'main site 5'            => array( array( 1 => 5 ), 5, 'wp_5_options' ),
	'main site 5, network 2' => array(
		array(
			1 => 5,
			2 => 3,
		),
		5,
		'wp_5_options',
	),
) as $label => [ $main_sites, $main_site, $table ] ) {
	foreach ( array( new RAN_WP_Branch_Updater_LockScopePrefixDatabase(), new RAN_WP_Branch_Updater_LockScopeDatabase() ) as $database ) {
		$case = $label . ' (' . $database::class . ')';
		RAN_WP_Branch_Updater_LockScopeState::reset( true, 2, $main_sites );
		$database->options = 'wp_2_options';
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Standalone CLI fixture models WordPress $wpdb global.
		$wpdb  = $database;
		$owner = new WordPressUpdaterLock();
		$other = new WordPressUpdaterLock();
		$token = $owner->acquire();
		TestWorkspace::assert_that( array( $table => $token ) === $database->rows, 'site 2 locks the main-site table: ' . $case );
		TestWorkspace::assert_that( $cached( $main_site ) === RAN_WP_Branch_Updater_LockScopeState::$deleted && 2 === RAN_WP_Branch_Updater_LockScopeState::$cache_blog_id, 'acquire clears the main-site cache and restores site 2: ' . $case );

		RAN_WP_Branch_Updater_LockScopeState::enter( 3 );
		$database->options = 'wp_3_options';
		$failure           = $fails( static fn () => $other->acquire() );
		TestWorkspace::assert_that( null !== $failure && ! $failure->ambiguous && FailureReason::LOCK_HELD === $failure->reason, 'site 3 is refused while site 2 holds the lock: ' . $case );
		TestWorkspace::assert_that( $token === $other->current_token() && array() === RAN_WP_Branch_Updater_LockScopeState::$deleted, 'site 3 reads the shared owner without touching a cache: ' . $case );
		TestWorkspace::assert_that( $owner->release( $token ) && array() === $database->rows, 'the owner releases the shared row: ' . $case );

		// WordPress runs automatic updates on the main site, so its own integer lock is the same row.
		$native                   = (string) time();
		$database->rows[ $table ] = $native;
		$failure                  = $fails( static fn () => $other->acquire() );
		TestWorkspace::assert_that( null !== $failure && FailureReason::LOCK_HELD === $failure->reason && $native === $other->current_token(), 'a live WordPress lock on the main site is respected: ' . $case );
		$database->rows[ $table ] = $stale;
		TestWorkspace::assert_that( null === $other->current_token() && array( $table => $stale ) === $database->rows, 'reading an expired row does not reclaim it: ' . $case );
		TestWorkspace::assert_that( $other->release( $other->acquire() ), 'an expired main-site row is reclaimed: ' . $case );

		RAN_WP_Branch_Updater_LockScopeState::enter( $main_site );
		$database->options = $table;
		TestWorkspace::assert_that( $owner->release( $owner->acquire() ), 'the main site locks its own table: ' . $case );
		TestWorkspace::assert_that( array_merge( $cached( $main_site ), $cached( $main_site ) ) === RAN_WP_Branch_Updater_LockScopeState::$deleted, 'the main site clears its own cache: ' . $case );
		TestWorkspace::assert_that( array( $table ) === array_values( array_unique( $database->tables ) ), 'no other options table is touched: ' . $case );
	}
}

// 3. A token keeps its acquired table and cache even when the current site and the resolved main site both change.
$switch = static function ( RAN_WP_Branch_Updater_LockScopeDatabase $database ): void {
	RAN_WP_Branch_Updater_LockScopeState::$main_network = 2;
	RAN_WP_Branch_Updater_LockScopeState::enter( 3 );
	$database->options = 'wp_3_options';
};
$setup  = static function (): RAN_WP_Branch_Updater_LockScopePrefixDatabase {
	RAN_WP_Branch_Updater_LockScopeState::reset(
		true,
		2,
		array(
			1 => 5,
			2 => 7,
		)
	);
	$database                       = new RAN_WP_Branch_Updater_LockScopePrefixDatabase();
	$database->options              = 'wp_2_options';
	$database->rows['wp_3_options'] = 'site-3-row';
	$database->rows['wp_7_options'] = (string) time();
	return $database;
};
$others = static fn ( RAN_WP_Branch_Updater_LockScopeDatabase $database ): array => array_diff_key( $database->rows, array( 'wp_5_options' => true ) );

$database = $setup();
$foreign  = $database->rows;
// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Standalone CLI fixture models WordPress $wpdb global.
$wpdb  = $database;
$lock  = new WordPressUpdaterLock();
$token = $lock->acquire();
$switch( $database );
TestWorkspace::assert_that( $token === $lock->current_token(), 'the current owner is read from the acquired table after a switch' );
TestWorkspace::assert_that( $lock->release( $token ) && $foreign === $database->rows, 'release after a switch removes only the acquired row' );
TestWorkspace::assert_that( $cached( 5 ) === RAN_WP_Branch_Updater_LockScopeState::$deleted && 3 === RAN_WP_Branch_Updater_LockScopeState::$cache_blog_id, 'release after a switch clears only the acquired cache and restores site 3' );
TestWorkspace::assert_that( $foreign['wp_7_options'] === $lock->current_token(), 'a released token no longer fixes the scope' );

// run() finalizes in the acquired scope too, and a replaced owner survives as LOCK_RELEASE.
$database = $setup();
$foreign  = $database->rows;
// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Standalone CLI fixture models WordPress $wpdb global.
$wpdb   = $database;
$result = $lock->run(
	static function () use ( $switch, $database ): int {
		$switch( $database );
		return 42;
	}
);
TestWorkspace::assert_that( 42 === $result && $foreign === $database->rows, 'run() releases the acquired row after a switch' );
$database    = $setup();
$replacement = time() . '.' . str_repeat( '2', 27 );
// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Standalone CLI fixture models WordPress $wpdb global.
$wpdb    = $database;
$failure = $fails(
	static fn () => $lock->run(
		static function () use ( $switch, $database, $replacement ): void {
			$switch( $database );
			$database->rows['wp_5_options'] = $replacement;
		}
	)
);
TestWorkspace::assert_that( null !== $failure && $failure->ambiguous && FailureReason::LOCK_RELEASE === $failure->reason, 'a lost lock stays visible as LOCK_RELEASE after a switch' );
TestWorkspace::assert_that( $replacement === $database->rows['wp_5_options'] && $foreign === $others( $database ) && array() === RAN_WP_Branch_Updater_LockScopeState::$deleted, 'the replacing owner, other rows and caches survive' );

// A failed release stays visible as LOCK_STORAGE and can be retried against the same row.
$database = $setup();
// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Standalone CLI fixture models WordPress $wpdb global.
$wpdb  = $database;
$token = $lock->acquire();
$switch( $database );
$database->failing_table = 'wp_5_options';
$failure                 = $fails( static fn () => $lock->release( $token ) );
TestWorkspace::assert_that( null !== $failure && $failure->ambiguous && FailureReason::LOCK_STORAGE === $failure->reason, 'a failed release stays visible as LOCK_STORAGE' );
TestWorkspace::assert_that( $token === $database->rows['wp_5_options'] && $foreign === $others( $database ), 'a failed release leaves every row in place' );
TestWorkspace::assert_that( $lock->release( $token ) && $foreign === $database->rows, 'a retried release still targets the acquired row' );

// A cache failure is an ambiguous LOCK_STORAGE failure, with the cache scope restored.
foreach ( array( 'cache_failure', 'switch_failure' ) as $property ) {
	$database = $setup();
	// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Standalone CLI fixture models WordPress $wpdb global.
	$wpdb  = $database;
	$cause = new RuntimeException( 'Fixture cache failure.' );
	$token = $lock->acquire();

	RAN_WP_Branch_Updater_LockScopeState::$$property = $cause;
	$failure = $fails( static fn () => $lock->release( $token ) );
	TestWorkspace::assert_that( null !== $failure && $failure->ambiguous && FailureReason::LOCK_STORAGE === $failure->reason && $cause === $failure->getPrevious(), 'release reports a cache failure: ' . $property );
	TestWorkspace::assert_that( 2 === RAN_WP_Branch_Updater_LockScopeState::$cache_blog_id && $foreign === $database->rows, 'release restores the cache scope: ' . $property );

	RAN_WP_Branch_Updater_LockScopeState::$$property = $cause;
	$failure = $fails( static fn () => $lock->acquire() );
	TestWorkspace::assert_that( null !== $failure && $failure->ambiguous && FailureReason::LOCK_STORAGE === $failure->reason, 'acquire reports a cache failure: ' . $property );
	TestWorkspace::assert_that( 2 === RAN_WP_Branch_Updater_LockScopeState::$cache_blog_id, 'acquire restores the cache scope: ' . $property );
}

// A stale takeover deletes only from the table it read, even if an overridden release() changes the main site.
$database                       = $setup();
$database->rows['wp_5_options'] = $stale;
$database->rows['wp_7_options'] = $stale;
// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Standalone CLI fixture models WordPress $wpdb global.
$wpdb     = $database;
$override = new class() extends WordPressUpdaterLock {
	public function release( string $token ): bool {
		RAN_WP_Branch_Updater_LockScopeState::$main_network = 2;
		return parent::release( $token );
	}
};
$token    = $override->acquire();
TestWorkspace::assert_that( $token === $database->rows['wp_5_options'] && $stale === $database->rows['wp_7_options'], 'a stale takeover stays in the table it read' );

// If taking over this instance's own expired token fails, a retried release still targets the acquired row.
$database                       = $setup();
$database->rows['wp_5_options'] = $stale;
// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Standalone CLI fixture models WordPress $wpdb global.
$wpdb     = $database;
$override = new class( $database ) extends WordPressUpdaterLock {
	public function __construct( private RAN_WP_Branch_Updater_LockScopeDatabase $database ) {}
	public function release( string $token ): bool {
		if ( 1 === RAN_WP_Branch_Updater_LockScopeState::$main_network ) {
			$this->database->failing_table = 'wp_5_options';
		}
		return parent::release( $token );
	}
};
// Tokens use the real clock, so model one acquired on site 5 more than an hour ago.
$hold_stale = static function ( WordPressUpdaterLock $holder ) use ( $stale ): void {
	( new ReflectionProperty( WordPressUpdaterLock::class, 'acquired_scopes' ) )->setValue(
		$holder,
		array(
			$stale => array(
				'table'   => 'wp_5_options',
				'site_id' => 5,
			),
		)
	);
};
$hold_stale( $override );
$failure = $fails( static fn () => $override->acquire() );
TestWorkspace::assert_that( null !== $failure && $failure->ambiguous && FailureReason::LOCK_STORAGE === $failure->reason, 'a failed takeover stays visible as LOCK_STORAGE' );
$switch( $database );
TestWorkspace::assert_that( $override->release( $stale ) && $foreign === $database->rows, 'a release retried after a failed takeover targets the acquired row' );

// If the main site changed and holds a copy of that token, takeover replaces only the copy it read.
$database                       = $setup();
$database->rows['wp_5_options'] = $stale;
$database->rows['wp_7_options'] = $stale;
// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Standalone CLI fixture models WordPress $wpdb global.
$wpdb = $database;
$lock = new WordPressUpdaterLock();
$hold_stale( $lock );
$switch( $database );
$token = $lock->acquire();
TestWorkspace::assert_that( $token === $database->rows['wp_7_options'] && $stale === $database->rows['wp_5_options'], 'takeover replaces the row it read, not the one first acquired' );
TestWorkspace::assert_that( $cached( 7 ) === array_values( array_unique( RAN_WP_Branch_Updater_LockScopeState::$deleted ) ), 'takeover clears only the cache of the row it read' );
// Only the first table still holds that token, so a true result means its row was the one removed.
TestWorkspace::assert_that( $lock->release( $stale ), 'the first token still releases its own row' );

// A token whose row was removed elsewhere no longer decides which owner is reported.
$database = $setup();
// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Standalone CLI fixture models WordPress $wpdb global.
$wpdb = $database;
$lock = new WordPressUpdaterLock();
$lock->acquire();
unset( $database->rows['wp_5_options'] );
$switch( $database );
TestWorkspace::assert_that( $foreign['wp_7_options'] === $lock->current_token(), 'an abandoned token does not hide the current owner' );

// 4. An unresolved main site or unsafe prefix fails closed before any table is touched.
$no_database = null;
$bad_prefix  = new RAN_WP_Branch_Updater_LockScopePrefixDatabase();
$bad_base    = new RAN_WP_Branch_Updater_LockScopeDatabase();
$no_prefix   = new class() {
	public string $options    = 'wp_options';
	public string $last_error = '';
};

$bad_prefix->base_prefix = 'wp_`; DROP';
$bad_base->base_prefix   = "wp_\n";
foreach ( array(
	'unavailable database'    => array( $no_database, 1, array( 1 => 1 ), null ),
	'invalid site prefix'     => array( $bad_prefix, 1, array( 1 => 1 ), null ),
	'invalid base prefix'     => array( $bad_base, 1, array( 1 => 1 ), null ),
	'missing prefix'          => array( $no_prefix, 1, array( 1 => 1 ), null ),
	'unresolved main site'    => array( new RAN_WP_Branch_Updater_LockScopePrefixDatabase(), 1, array( 1 => 0 ), null ),
	'unresolved main network' => array( new RAN_WP_Branch_Updater_LockScopePrefixDatabase(), 0, array( 0 => 3 ), null ),
	'throwing network lookup' => array( new RAN_WP_Branch_Updater_LockScopePrefixDatabase(), 1, array( 1 => 1 ), new RuntimeException( 'Fixture network failure.' ) ),
) as $label => [ $database, $main_network, $main_sites, $network_failure ] ) {
	RAN_WP_Branch_Updater_LockScopeState::reset( true, 2, $main_sites );
	RAN_WP_Branch_Updater_LockScopeState::$main_network    = $main_network;
	RAN_WP_Branch_Updater_LockScopeState::$network_failure = $network_failure;
	// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Standalone CLI fixture models WordPress $wpdb global.
	$wpdb       = $database;
	$lock       = new WordPressUpdaterLock();
	$live_token = time() . '.' . str_repeat( '9', 27 );
	foreach ( array( static fn () => $lock->acquire(), static fn () => $lock->current_token(), static fn () => $lock->verify( $live_token ), static fn () => $lock->release( $stale ) ) as $operation ) {
		$failure = $fails( $operation );
		TestWorkspace::assert_that( null !== $failure && $failure->ambiguous && FailureReason::LOCK_STORAGE === $failure->reason, 'fails closed as ambiguous LOCK_STORAGE: ' . $label );
	}
	TestWorkspace::assert_that( ! $database instanceof RAN_WP_Branch_Updater_LockScopeDatabase || array() === $database->tables, 'touches no table: ' . $label );
}

// 5. Public clear_retained_lock() and take_retained_lock() contract for custom BranchHost::with_lock() adapters and nested run() refusal preservation.
RAN_WP_Branch_Updater_LockScopeState::reset( false );
$retain_db = new RAN_WP_Branch_Updater_LockScopePrefixDatabase();
// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Standalone CLI fixture models WordPress $wpdb global.
$wpdb = $retain_db;
WordPressUpdaterLock::clear_retained_lock();
TestWorkspace::assert_that( ! WordPressUpdaterLock::take_retained_lock(), 'fresh clear_retained_lock() leaves take_retained_lock() false' );
WordPressUpdaterLock::retain_lock();
TestWorkspace::assert_that( WordPressUpdaterLock::take_retained_lock() && ! WordPressUpdaterLock::take_retained_lock(), 'take_retained_lock() returns true once and clears the signal' );
WordPressUpdaterLock::retain_lock();
WordPressUpdaterLock::clear_retained_lock();
TestWorkspace::assert_that( ! WordPressUpdaterLock::take_retained_lock(), 'clear_retained_lock() clears a stale prior retain signal' );

$outer_lock = new WordPressUpdaterLock();
$nested_ref = false;
$outer_lock->run(
	static function () use ( $outer_lock, &$nested_ref ): void {
		WordPressUpdaterLock::retain_lock();
		try {
			$outer_lock->run( static fn (): int => 1 );
		} catch ( BranchFailure $err ) {
			$nested_ref = FailureReason::LOCK_HELD === $err->reason;
		}
	}
);
TestWorkspace::assert_that( $nested_ref && isset( $retain_db->rows['wp_options'] ), 'refused nested run() does not clear outer retain_lock signal; outer auto_updater.lock stays held' );

echo "PASS updater lock scope on single-site, multisite and multi-network installations\n";
