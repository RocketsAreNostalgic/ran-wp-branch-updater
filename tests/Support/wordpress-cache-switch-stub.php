<?php
/**
 * Optional WordPress wp_cache_switch_to_blog() compatibility stub for lock-scope unit tests.
 *
 * Loaded separately from wordpress-lock-scope-stubs.php so isolated tests can prove fallback
 * behavior both before and after wp_cache_switch_to_blog() is defined.
 */

declare(strict_types=1);

use RAN\WPBranchUpdater\V1\Tests\Support\LockScopeState;

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Models WordPress 7.0 cache-compat.php wp_cache_switch_to_blog().
function wp_cache_switch_to_blog( int $blog_id ): void {
	$wp_object_cache = $GLOBALS['wp_object_cache'] ?? null;
	if ( is_object( $wp_object_cache ) && method_exists( $wp_object_cache, 'switch_to_blog' ) ) {
		$wp_object_cache->switch_to_blog( $blog_id );
		return;
	}
	// WordPress rebuilds the cache for the current site, whatever site was asked for.
	LockScopeState::$cache_blog_id = LockScopeState::$blog_id;
}
