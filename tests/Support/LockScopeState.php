<?php
/**
 * Shared site, network, and object-cache stub state for updater-lock scope tests.
 *
 * Syncs multisite mode with WordPressStubState so the shared is_multisite() stub and
 * lock-scope multisite/cache stubs observe a single consistent test state.
 */

declare(strict_types=1);

namespace RAN\WPBranchUpdater\V1\Tests\Support;

use Throwable;

/**
 * Shared state holder backing tests/Support/wordpress-lock-scope-stubs.php.
 */
final class LockScopeState {
	public static int $blog_id          = 1;
	public static int $cache_blog_id    = 1;
	public static int $previous_blog_id = 1;
	public static int $main_network     = 1;
	/** @var array<int, int> Main site by network ID. */
	public static array $main_sites = array( 1 => 1 );
	/** @var list<string> Cache deletions recorded as "blog:group:key". */
	public static array $deleted              = array();
	public static ?Throwable $cache_failure   = null;
	public static ?Throwable $switch_failure  = null;
	public static ?Throwable $network_failure = null;

	/** @param array<int, int> $main_sites */
	public static function reset( bool $multisite, int $blog_id = 1, array $main_sites = array( 1 => 1 ) ): void {
		WordPressStubState::$multisite = $multisite;
		self::$main_network            = 1;
		self::$main_sites              = $main_sites;
		self::$cache_failure           = null;
		self::$switch_failure          = null;
		self::$network_failure         = null;
		self::enter( $blog_id );
	}

	/** Model switch_to_blog(): the current site and its cache scope move together. */
	public static function enter( int $blog_id ): void {
		self::$blog_id       = $blog_id;
		self::$cache_blog_id = $blog_id;
		self::$deleted       = array();
	}
}
